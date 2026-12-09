<?php

use Langsys\OpenApiDocsGenerator\Generators\DtoSchemaBuilder;
use Langsys\OpenApiDocsGenerator\Generators\ExampleGenerator;
use Langsys\OpenApiDocsGenerator\Generators\OpenApiGenerator;
use Psr\Log\NullLogger;

beforeEach(function () {
    $this->tempDir = sys_get_temp_dir() . '/openapi-data-map-' . uniqid();
    mkdir($this->tempDir, 0777, true);
    $this->docsFile = $this->tempDir . '/api-docs.json';
});

afterEach(function () {
    @unlink($this->docsFile);
    @rmdir($this->tempDir);
});

function generateWithDataMaps(string $docsFile, array $annotationDirs): array
{
    $fixturesDir = dirname(__DIR__) . '/DataMapFixtures';

    (new OpenApiGenerator(
        annotationsDir: [$fixturesDir, ...$annotationDirs],
        docsFile: $docsFile,
        yamlDocsFile: dirname($docsFile) . '/api-docs.yaml',
        securitySchemesConfig: [],
        securityConfig: [],
        scanOptions: ['open_api_spec_version' => '3.0.0'],
        constants: [],
        basePath: null,
        yamlCopy: false,
        endpointParametersConfig: [],
        dtoSchemaBuilder: new DtoSchemaBuilder($fixturesDir, new ExampleGenerator([], []), []),
        logger: new NullLogger(),
        validateRefs: 'strict',
    ))->generateDocs();

    return json_decode(file_get_contents($docsFile), true)['components']['schemas'];
}

test('a map\'s value schema is kept by pruning and its $ref resolves under strict validation', function () {
    $schemas = generateWithDataMaps($this->docsFile, []);

    expect($schemas)->toHaveKeys(['AddressFormsResponse', 'AddressForms', 'AddressFormLocale'])
        ->and($schemas)->not->toHaveKey('Unused')
        ->and($schemas['AddressForms']['properties']['locales'])->toEqual([
            'description' => 'Locales by code',
            'type' => 'object',
            'additionalProperties' => ['$ref' => '#/components/schemas/AddressFormLocale'],
            'example' => ['es-cr' => ['language' => 'es', 'offered' => ['tu', 'vos', 'usted']]],
        ]);
});

test('the example shows the value schema the document keeps, a hand-written one over the DTO', function () {
    $schemas = generateWithDataMaps($this->docsFile, [dirname(__DIR__) . '/DataMapOverrideFixtures']);

    expect($schemas['AddressFormLocale']['properties'])->toHaveKeys(['code'])
        ->and($schemas['AddressForms']['properties']['locales']['example'])->toBe(['es-cr' => ['code' => 'fr-ca']]);
});
