<?php

namespace Langsys\OpenApiDocsGenerator\Generators;

use Langsys\OpenApiDocsGenerator\Data\ErrorDefinition;
use Langsys\OpenApiDocsGenerator\Data\SelectionReport;
use Langsys\OpenApiDocsGenerator\Exceptions\OpenApiDocsException;
use OpenApi\Annotations as OA;
use OpenApi\Generator;
use OpenApi\Processors\BuildPaths;
use Psr\Log\LoggerInterface;
use Symfony\Component\Yaml\Yaml;

class OpenApiGenerator
{
    public const OPEN_API_DEFAULT_SPEC_VERSION = '3.0.0';

    private const OPERATION_METHODS = ['get', 'post', 'put', 'patch', 'delete', 'head', 'options', 'trace'];

    private OA\OpenApi $openApi;

    private ?SelectionReport $selectionReport = null;

    /** @var array<int, array{ref: string, location: string}> */
    private array $unresolvedReferences = [];

    /** Scalar `@OA\Info` fields a per-set `info` override may set directly. */
    private const INFO_SCALAR_FIELDS = ['title', 'description', 'version', 'termsOfService', 'summary'];

    /**
     * @param  OperationSelector|null  $operationSelector  When set, filters the document to a documentation set.
     * @param  array<int, array<string, mixed>>|null  $securityOverride  Per-operation security requirement to force
     *                                                                    (e.g. [['apiKey' => []]]), or null to leave untouched.
     * @param  bool  $pruneComponents  Remove components/tags not reachable from the surviving operations.
     *                                 On by default so no generated document ships unused schemas; a filtered
     *                                 set always prunes regardless (see GeneratorFactory).
     * @param  string  $validateRefs  Unresolved-$ref detection: 'off' (default), 'warn' (report), or 'strict' (fail).
     * @param  array<string, mixed>|null  $infoOverride  Per-set `info` fields (title/description/version/…) deep-merged
     *                                                    over the scanned `@OA\Info`; unspecified fields fall back to it.
     */
    public function __construct(
        private array $annotationsDir,
        private string $docsFile,
        private string $yamlDocsFile,
        private array $securitySchemesConfig,
        private array $securityConfig,
        private array $scanOptions,
        private array $constants,
        private ?string $basePath,
        private bool $yamlCopy,
        private array $endpointParametersConfig,
        private DtoSchemaBuilder $dtoSchemaBuilder,
        private ?LoggerInterface $logger = null,
        private ?OperationSelector $operationSelector = null,
        private ?array $securityOverride = null,
        private bool $pruneComponents = true,
        private string $validateRefs = 'off',
        private ?array $infoOverride = null,
        private ?OperationErrorAttacher $errorAttacher = null,
        private ?QueryParameterAttacher $queryParameterAttacher = null,
    ) {}

    /** Name of the error-code enum added by scopeErrorsToOperations(); kept as a prune root. */
    private ?string $errorCodeSchemaName = null;

    /**
     * The report from the last operation-selection pass, or null if no filter ran.
     */
    public function getSelectionReport(): ?SelectionReport
    {
        return $this->selectionReport;
    }

    /**
     * Unresolved `$ref`s found in the last generation (empty unless validate_refs
     * is enabled). Each entry is ['ref' => …, 'location' => 'METHOD /path'].
     *
     * @return array<int, array{ref: string, location: string}>
     */
    public function getUnresolvedReferences(): array
    {
        return $this->unresolvedReferences;
    }

    /**
     * Run the full generation pipeline.
     *
     * @throws OpenApiDocsException
     */
    public function generateDocs(): void
    {
        $this->prepareDirectory();
        $this->defineConstants();
        $this->scanFilesForDocumentation();
        $this->selectOperations();
        $this->applySecurityOverride();
        $this->buildAndMergeDtoSchemas();
        $this->attachOperationErrors();
        $this->attachQueryParameters();
        $this->enrichEndpointParameters();
        $this->scopeErrorsToOperations();
        $this->pruneComponentsAndTags();
        $this->populateServers();
        $this->applyInfoOverride();
        $this->validateReferences();
        $this->saveJson();
        $this->injectSecurity();
        $this->makeYamlCopy();
    }

    /**
     * Filter the document to a documentation set (operations + a selection report).
     */
    private function selectOperations(): void
    {
        if ($this->operationSelector === null) {
            return;
        }

        $this->selectionReport = $this->operationSelector->select($this->openApi);
    }

    /**
     * Force the configured security requirement onto every surviving operation.
     *
     * Used by filtered sets to keep the displayed auth consistent with the
     * ground-truth filter (e.g. an api-key set shows only apiKey), instead of
     * rendering drifted hand-written security annotations.
     */
    private function applySecurityOverride(): void
    {
        if ($this->securityOverride === null || $this->securityOverride === []) {
            return;
        }

        if ($this->openApi->paths === Generator::UNDEFINED || ! is_array($this->openApi->paths)) {
            return;
        }

        foreach ($this->openApi->paths as $pathItem) {
            foreach (self::OPERATION_METHODS as $method) {
                $operation = $pathItem->{$method};
                if ($operation === Generator::UNDEFINED) {
                    continue;
                }

                $operation->security = $this->securityOverride;
            }
        }
    }

    /**
     * Remove components and tags not reachable from the surviving operations.
     */
    private function pruneComponentsAndTags(): void
    {
        if (! $this->pruneComponents) {
            return;
        }

        // The error-code enum is a reference page in its own right: keep it even
        // though no operation $refs it directly.
        $roots = $this->errorCodeSchemaName === null ? [] : ['#/components/schemas/' . $this->errorCodeSchemaName];

        (new ComponentTagPruner())->prune($this->openApi, $roots);
    }

    /**
     * Detect referenced-but-undefined `$ref`s in the assembled document.
     *
     * Runs on the in-memory model before saving (its `$ref`s match the final JSON;
     * config-injected security schemes are referenced by name, not `$ref`, so they
     * don't affect this check). 'warn' records them for the console command;
     * 'strict' throws so a broken spec is never written; 'off' (default) skips.
     *
     * @throws OpenApiDocsException
     */
    private function validateReferences(): void
    {
        $mode = strtolower($this->validateRefs);

        if ($mode !== 'warn' && $mode !== 'strict') {
            return;
        }

        $document = json_decode(json_encode($this->openApi) ?: '{}', true);
        if (! is_array($document)) {
            return;
        }

        $this->unresolvedReferences = (new ReferenceValidator())->unresolvedRefs($document);

        if ($this->unresolvedReferences === []) {
            return;
        }

        if ($this->logger !== null) {
            foreach ($this->unresolvedReferences as $unresolved) {
                $this->logger->warning(sprintf(
                    '[openapi-docs] unresolved $ref %s (used at %s)',
                    $unresolved['ref'],
                    $unresolved['location'],
                ));
            }
        }

        if ($mode === 'strict') {
            $refs = implode(', ', array_map(
                static fn (array $unresolved): string => $unresolved['ref'],
                $this->unresolvedReferences,
            ));

            throw new OpenApiDocsException(
                "Generation aborted: the document contains unresolved \$ref(s): {$refs}"
            );
        }
    }

    /**
     * Ensure the output directory exists and is writable.
     *
     * @throws OpenApiDocsException
     */
    private function prepareDirectory(): void
    {
        $directory = dirname($this->docsFile);

        if (! is_dir($directory)) {
            if (! mkdir($directory, 0777, true) && ! is_dir($directory)) {
                throw new OpenApiDocsException(
                    "Unable to create output directory: {$directory}"
                );
            }
        }

        if (! is_writable($directory)) {
            throw new OpenApiDocsException(
                "Output directory is not writable: {$directory}"
            );
        }
    }

    /**
     * Define PHP constants from config for use in annotations.
     */
    private function defineConstants(): void
    {
        foreach ($this->constants as $key => $value) {
            defined($key) || define($key, $value);
        }
    }

    /**
     * Scan annotation directories using zircote/swagger-php to build the OpenAPI model.
     */
    private function scanFilesForDocumentation(): void
    {
        $dirs = array_filter($this->annotationsDir, 'is_dir');

        if (empty($dirs)) {
            throw new OpenApiDocsException(
                'No valid annotation directories to scan. Check paths.annotations in your openapi-docs config.'
            );
        }

        $generator = new Generator($this->logger);

        // Set OpenAPI spec version
        $version = $this->scanOptions['open_api_spec_version'] ?? self::OPEN_API_DEFAULT_SPEC_VERSION;
        if (method_exists($generator, 'setVersion')) {
            $generator->setVersion($version);
        }

        // Configure processors: inject custom ones after BuildPaths
        $this->configureProcessors($generator);

        // Set processor configuration
        $defaultProcessorsConfig = $this->scanOptions['default_processors_configuration'] ?? [];
        if (! empty($defaultProcessorsConfig) && method_exists($generator, 'setConfig')) {
            $generator->setConfig($defaultProcessorsConfig);
        }

        // Set custom analyser if configured
        $analyser = $this->scanOptions['analyser'] ?? null;
        if ($analyser !== null) {
            $generator->setAnalyser($analyser);
        }

        // Build the file finder from annotation directories
        $exclude = $this->scanOptions['exclude'] ?? [];
        $pattern = $this->scanOptions['pattern'] ?? null;
        $finder = \OpenApi\Util::finder($dirs, $exclude, $pattern);

        // Generate the OpenAPI model (skip validation — DTO schemas haven't been merged yet)
        $analysis = $this->scanOptions['analysis'] ?? null;
        $this->openApi = $generator->generate($finder, $analysis, validate: false);
    }

    /**
     * Configure processors, injecting custom ones after BuildPaths.
     */
    private function configureProcessors(Generator $generator): void
    {
        $customProcessors = $this->scanOptions['processors'] ?? [];

        if (empty($customProcessors)) {
            return;
        }

        $defaultProcessors = $generator->getProcessors();
        $processors = [];

        foreach ($defaultProcessors as $processor) {
            $processors[] = $processor;

            // Insert custom processors after BuildPaths
            if ($processor instanceof BuildPaths) {
                foreach ($customProcessors as $customProcessor) {
                    if (is_string($customProcessor)) {
                        $customProcessor = new $customProcessor();
                    }
                    $processors[] = $customProcessor;
                }
            }
        }

        $generator->setProcessors($processors);
    }

    /**
     * Build DTO schemas and merge them into the OpenAPI model.
     *
     * Hand-written (annotation-defined) schemas take precedence.
     * DTO-generated schemas are only added if no schema with the same name exists.
     */
    private function buildAndMergeDtoSchemas(): void
    {
        $dtoSchemas = $this->dtoSchemaBuilder->buildAll();

        if (empty($dtoSchemas)) {
            return;
        }

        // Initialize components if undefined
        if ($this->openApi->components === Generator::UNDEFINED) {
            $this->openApi->components = new OA\Components([]);
        }

        // Initialize schemas array if undefined
        if ($this->openApi->components->schemas === Generator::UNDEFINED) {
            $this->openApi->components->schemas = [];
        }

        foreach ($dtoSchemas as $schema) {
            if (! $this->schemaExists($schema->schema)) {
                $this->openApi->components->schemas[] = $schema;
            }
        }

        // A #[DataMap]'s example shows its value schema as the document keeps it.
        $this->dtoSchemaBuilder->fillDataMapExamples($this->openApi->components->schemas);

        $this->mergeErrorResponses();
    }

    /**
     * Attach declared (`#[Throws]`) and implied error responses to operations.
     *
     * Runs after the error schemas and reusable responses exist and before
     * pruning, so the refs it adds are part of the closure the pruner keeps.
     *
     * @throws OpenApiDocsException when a declared error class isn't a documented error.
     */
    private function attachOperationErrors(): void
    {
        $this->errorAttacher?->attach(
            $this->openApi,
            $this->dtoSchemaBuilder->getErrorDefinitions(),
            $this->dtoSchemaBuilder->getErrorEnvelope(),
            $this->dtoSchemaBuilder->getErrorContract(),
        );
    }

    /**
     * Document query parameters from the #[QueryParameters] Data class each action takes.
     *
     * Runs before enrichEndpointParameters(), so the `$ref`s it adds to shared
     * components are replaced per endpoint like hand-written ones.
     *
     * @throws OpenApiDocsException when an operation documents one of them by hand.
     */
    private function attachQueryParameters(): void
    {
        $this->queryParameterAttacher?->attach($this->openApi);
    }

    /**
     * Errors discovered by the DTO builder (see getErrorDefinitions()).
     *
     * @return \Langsys\OpenApiDocsGenerator\Data\ErrorDefinition[]
     */
    public function getErrorDefinitions(): array
    {
        return $this->dtoSchemaBuilder->getErrorDefinitions();
    }

    /**
     * Emit a reusable `components.responses.{Name}` for every discovered error:
     * "`code`: MESSAGE" as description (the notation shared-status responses list,
     * see ErrorDefinition::codeAndMessage()), `application/json` content `$ref`ing
     * the `{Name}Response` envelope, and `x-http-status` from its STATUS.
     * An annotation-defined response with the same name takes precedence.
     * Errors no operation references are removed later by scopeErrorsToOperations().
     */
    private function mergeErrorResponses(): void
    {
        $definitions = $this->dtoSchemaBuilder->getErrorDefinitions();
        if ($definitions === []) {
            return;
        }

        if ($this->openApi->components->responses === Generator::UNDEFINED) {
            $this->openApi->components->responses = [];
        }

        $existing = [];
        foreach ($this->openApi->components->responses as $response) {
            if ($response->response !== Generator::UNDEFINED) {
                $existing[(string) $response->response] = true;
            }
        }

        foreach ($definitions as $definition) {
            if (isset($existing[$definition->schemaName])) {
                continue;
            }

            $this->openApi->components->responses[] = new OA\Response([
                'response' => $definition->schemaName,
                'description' => $definition->codeAndMessage(),
                'content' => [
                    new OA\MediaType([
                        'mediaType' => 'application/json',
                        'schema' => new OA\Schema(['ref' => '#/components/schemas/' . $definition->responseSchemaName]),
                    ]),
                ],
                'x' => ['http-status' => $definition->status],
            ]);
        }
    }

    /**
     * Document only the errors the documentation set's operations reference.
     *
     * An error no operation can return is an internal failure mode, not API
     * surface. Its components (details, Body, Response, components.responses) are
     * removed whether or not `prune_unused_components` is on, and the error-code
     * enum is added listing exactly the errors that remain, so each set publishes
     * an honest code list. Reachability is the `$ref` closure from the operations,
     * which counts #[Throws], implied errors and hand-written refs alike. With
     * pruning off, every kept non-error component is a root too, so a schema that
     * stays is never left pointing at a removed error.
     */
    private function scopeErrorsToOperations(): void
    {
        $this->errorCodeSchemaName = null;
        $definitions = $this->dtoSchemaBuilder->getErrorDefinitions();

        if ($definitions === [] || $this->openApi->components === Generator::UNDEFINED) {
            return;
        }

        $pruner = new ComponentTagPruner();

        $errorRefs = [];
        foreach ($definitions as $definition) {
            foreach ($this->errorComponentRefs($definition) as $ref) {
                $errorRefs[$ref] = true;
            }
        }

        $roots = [];
        if (! $this->pruneComponents) {
            foreach ($pruner->componentRefs($this->openApi) as $ref) {
                if (! isset($errorRefs[$ref])) {
                    $roots[] = $ref;
                }
            }
        }

        $reachable = $pruner->reachableRefs($this->openApi, $roots);
        $unreachable = array_diff_key($errorRefs, $reachable);

        foreach (['schemas' => ['schemas', 'schema'], 'responses' => ['responses', 'response']] as $property => [$segment, $nameProperty]) {
            $collection = $this->openApi->components->{$property};

            if ($collection === Generator::UNDEFINED || ! is_array($collection)) {
                continue;
            }

            $kept = array_values(array_filter(
                $collection,
                static function (object $component) use ($segment, $nameProperty, $unreachable): bool {
                    $name = $component->{$nameProperty};

                    return ! (is_string($name) && isset($unreachable['#/components/' . $segment . '/' . $name]));
                },
            ));

            $this->openApi->components->{$property} = $kept === [] ? Generator::UNDEFINED : $kept;
        }

        $documented = array_values(array_filter(
            $definitions,
            static fn (ErrorDefinition $definition): bool => isset($reachable['#/components/schemas/' . $definition->bodySchemaName]),
        ));

        $enum = $this->dtoSchemaBuilder->buildErrorCodeSchema($documented);

        if ($enum === null) {
            return;
        }

        if ($this->openApi->components->schemas === Generator::UNDEFINED) {
            $this->openApi->components->schemas = [];
        }

        if (! $this->schemaExists($enum->schema)) {
            $this->openApi->components->schemas[] = $enum;
        }

        $this->errorCodeSchemaName = $enum->schema;
    }

    /**
     * Refs of the components generated for one error.
     *
     * @return array<int, string>
     */
    private function errorComponentRefs(ErrorDefinition $definition): array
    {
        $refs = [
            '#/components/schemas/' . $definition->bodySchemaName,
            '#/components/schemas/' . $definition->responseSchemaName,
            '#/components/responses/' . $definition->schemaName,
        ];

        if ($definition->hasDetails) {
            $refs[] = '#/components/schemas/' . $definition->schemaName;
        }

        return $refs;
    }

    /**
     * Check if a schema with the given name already exists in the OpenAPI model.
     */
    private function schemaExists(string $schemaName): bool
    {
        if ($this->openApi->components === Generator::UNDEFINED) {
            return false;
        }

        if ($this->openApi->components->schemas === Generator::UNDEFINED) {
            return false;
        }

        foreach ($this->openApi->components->schemas as $existing) {
            if ($existing->schema === $schemaName) {
                return true;
            }
        }

        return false;
    }

    /**
     * If a base path is configured, add it as a Server entry.
     */
    private function populateServers(): void
    {
        if ($this->basePath === null || $this->basePath === '') {
            return;
        }

        $server = new OA\Server(['url' => $this->basePath]);

        if ($this->openApi->servers === Generator::UNDEFINED) {
            $this->openApi->servers = [];
        }

        $this->openApi->servers[] = $server;
    }

    /**
     * Apply a documentation set's `info` override onto the scanned `@OA\Info`.
     *
     * Only the fields present in the override are set, so unspecified fields
     * (version, contact, …) fall back to the annotation. `contact` and `license`
     * are deep-merged so their unspecified sub-fields survive too. If no `@OA\Info`
     * was scanned, one is created from the override.
     */
    private function applyInfoOverride(): void
    {
        if ($this->infoOverride === null || $this->infoOverride === []) {
            return;
        }

        if (! $this->openApi->info instanceof OA\Info) {
            $this->openApi->info = new OA\Info([]);
        }

        $info = $this->openApi->info;

        foreach ($this->infoOverride as $key => $value) {
            if (in_array($key, self::INFO_SCALAR_FIELDS, true)) {
                $info->{$key} = $value;
                continue;
            }

            if ($key === 'contact' && is_array($value)) {
                $info->contact = $this->mergeInfoChild($info->contact, OA\Contact::class, $value);
                continue;
            }

            if ($key === 'license' && is_array($value)) {
                $info->license = $this->mergeInfoChild($info->license, OA\License::class, $value);
                continue;
            }

            if ($this->logger !== null) {
                $this->logger->warning("[openapi-docs] ignoring unknown info override field '{$key}'");
            }
        }
    }

    /**
     * Deep-merge an override array onto a nested `@OA\Info` child (contact/license),
     * preserving any scanned sub-fields the override doesn't specify.
     *
     * @param  class-string<OA\AbstractAnnotation>  $class
     * @param  array<string, mixed>  $override
     */
    private function mergeInfoChild(mixed $existing, string $class, array $override): OA\AbstractAnnotation
    {
        $child = $existing instanceof $class ? $existing : new $class([]);

        foreach ($override as $key => $value) {
            $child->{$key} = $value;
        }

        return $child;
    }

    /**
     * Enrich endpoint parameters (order_by/filter_by) if enabled and resolver is configured.
     */
    private function enrichEndpointParameters(): void
    {
        if (empty($this->endpointParametersConfig['enabled'])) {
            return;
        }

        $resolverClass = $this->endpointParametersConfig['resolver']
            ?? \Langsys\OpenApiDocsGenerator\Resolvers\DatabaseEndpointParameterResolver::class;

        $fieldTypesResolver = $this->endpointParametersConfig['field_types_resolver'] ?? null;

        $resolver = $fieldTypesResolver !== null && is_callable($fieldTypesResolver)
            ? new $resolverClass($fieldTypesResolver)
            : new $resolverClass();

        $enricher = new EndpointParameterEnricher(
            resolver: $resolver,
            parameterNames: $this->endpointParametersConfig['parameters'] ?? ['order_by', 'filter_by'],
            includeExtensions: $this->endpointParametersConfig['include_extensions'] ?? true,
        );

        $enricher->enrich($this->openApi);
    }

    /**
     * Save the OpenAPI model as a JSON file.
     */
    private function saveJson(): void
    {
        $this->openApi->saveAs($this->docsFile);
    }

    /**
     * Inject security definitions from config into the generated JSON.
     */
    private function injectSecurity(): void
    {
        $schemesConfig = $this->securitySchemesConfig;
        $securityConfig = $this->securityConfig;

        // When a security override is in effect, the set advertises only the
        // override's schemes: drive the global requirement from the override and
        // restrict injected schemes to the ones it names (so we don't advertise,
        // e.g., bearerAuth the set never uses).
        if ($this->securityOverride !== null && $this->securityOverride !== []) {
            $allowed = array_flip($this->securityOverrideSchemeNames());
            $schemesConfig = array_intersect_key($schemesConfig, $allowed);
            $securityConfig = $this->securityOverride;
        }

        if (empty($schemesConfig) && empty($securityConfig)) {
            return;
        }

        $security = new SecurityDefinitions(
            securitySchemesConfig: $schemesConfig,
            securityConfig: $securityConfig,
        );

        $security->generate($this->docsFile);
    }

    /**
     * The distinct security-scheme names referenced by the configured override.
     *
     * @return array<int, string>
     */
    private function securityOverrideSchemeNames(): array
    {
        $names = [];

        foreach ($this->securityOverride ?? [] as $requirement) {
            if (is_array($requirement)) {
                foreach (array_keys($requirement) as $name) {
                    $names[(string) $name] = true;
                }
            }
        }

        return array_keys($names);
    }

    /**
     * If YAML copy is enabled, convert the JSON output to YAML.
     */
    private function makeYamlCopy(): void
    {
        if (! $this->yamlCopy) {
            return;
        }

        $jsonContent = file_get_contents($this->docsFile);
        $data = json_decode($jsonContent, true);

        $yaml = Yaml::dump(
            $data,
            20,
            2,
            Yaml::DUMP_OBJECT_AS_MAP ^ Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE
        );

        file_put_contents($this->yamlDocsFile, $yaml);
    }
}
