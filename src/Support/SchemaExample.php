<?php

namespace Langsys\OpenApiDocsGenerator\Support;

use OpenApi\Annotations as OA;
use OpenApi\Generator;

/**
 * The example value a set of component schemas describes, built only from the
 * examples those schemas already advertise: a schema's own `example`, a one-item list
 * of its items' example, an object of its properties' examples, or the example of
 * what it references. A property with no example anywhere (a free-form object) is
 * left out rather than invented.
 *
 * References are followed at most MAX_REF_DEPTH deep, and never back into one already
 * on the path, so schemas that refer to each other give an example of bounded size.
 *
 * An array property carries its example on `items`, the only place a scalar
 * `#[Example]` can sit, so a list of one is what the schema actually advertises.
 */
final class SchemaExample
{
    private const COMPONENT_PREFIX = '#/components/schemas/';

    /** How many references one path follows, the named schema itself included. */
    public const MAX_REF_DEPTH = 4;

    /**
     * @param  array<string, array<string, mixed>>  $schemas  Serialized component schemas by name.
     * @param  array<string, array<string, string>>  $mapKeys  The example key of each `#[DataMap]`
     *                                                          property without an example of its own,
     *                                                          by schema name, then property name.
     */
    private function __construct(
        private readonly array $schemas,
        private readonly array $mapKeys,
    ) {
    }

    /**
     * @param  iterable<OA\Schema>  $schemas
     * @param  array<string, array<string, string>>  $mapKeys
     */
    public static function fromSchemas(iterable $schemas, array $mapKeys = []): self
    {
        $index = [];

        foreach ($schemas as $schema) {
            $name = $schema->schema ?? Generator::UNDEFINED;

            if (is_string($name) && $name !== '' && $name !== Generator::UNDEFINED) {
                $index[$name] = json_decode(json_encode($schema), true);
            }
        }

        return new self($index, $mapKeys);
    }

    public static function fromOpenApi(OA\OpenApi $openapi): self
    {
        if ($openapi->components === Generator::UNDEFINED
            || $openapi->components->schemas === Generator::UNDEFINED
            || ! is_array($openapi->components->schemas)) {
            return new self([], []);
        }

        return self::fromSchemas($openapi->components->schemas);
    }

    /**
     * The example of the named component schema, or null when it has none or isn't there.
     */
    public function ofSchema(string $name): mixed
    {
        return $this->walk(['$ref' => self::COMPONENT_PREFIX . $name], null, []);
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  string|null  $owner  The component schema whose own `properties` these are.
     * @param  array<int, string>  $seen  Refs already followed, so a cycle can't recurse forever.
     */
    private function walk(array $schema, ?string $owner, array $seen): mixed
    {
        if (array_key_exists('example', $schema)) {
            return $schema['example'];
        }

        if (isset($schema['$ref']) && is_string($schema['$ref'])) {
            $ref = $schema['$ref'];

            if (in_array($ref, $seen, true) || count($seen) >= self::MAX_REF_DEPTH) {
                return null;
            }

            $name = substr($ref, strrpos($ref, '/') + 1);
            $target = $this->schemas[$name] ?? null;

            return $target === null ? null : $this->walk($target, $name, [...$seen, $ref]);
        }

        if (isset($schema['allOf']) && is_array($schema['allOf'])) {
            $merged = [];

            foreach ($schema['allOf'] as $part) {
                $value = is_array($part) ? $this->walk($part, null, $seen) : null;

                if (is_array($value)) {
                    $merged = [...$merged, ...$value];
                }
            }

            return $merged === [] ? null : $merged;
        }

        if (isset($schema['items']) && is_array($schema['items'])) {
            $item = $this->walk($schema['items'], null, $seen);

            return $item === null ? null : [$item];
        }

        if (isset($schema['properties']) && is_array($schema['properties'])) {
            $object = [];

            foreach ($schema['properties'] as $name => $property) {
                $value = is_array($property) ? $this->propertyExample($property, $owner, (string) $name, $seen) : null;

                if ($value !== null) {
                    $object[$name] = $value;
                }
            }

            return $object === [] ? null : $object;
        }

        return null;
    }

    /**
     * A property's example: a `#[DataMap]` property without one of its own is its value
     * schema's example under the attribute's key.
     *
     * @param  array<string, mixed>  $property
     * @param  array<int, string>  $seen
     */
    private function propertyExample(array $property, ?string $owner, string $name, array $seen): mixed
    {
        $key = $owner === null ? null : ($this->mapKeys[$owner][$name] ?? null);

        if ($key === null
            || array_key_exists('example', $property)
            || ! isset($property['additionalProperties'])
            || ! is_array($property['additionalProperties'])) {
            return $this->walk($property, null, $seen);
        }

        // The owner was reached by its $ref, so it is in $seen: a map of its own kind stops.
        $value = $this->walk($property['additionalProperties'], null, $seen);

        return $value === null ? null : [$key => $value];
    }
}
