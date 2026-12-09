<?php

use Langsys\OpenApiDocsGenerator\Exceptions\OpenApiDocsException;
use Langsys\OpenApiDocsGenerator\Generators\DtoSchemaBuilder;
use Langsys\OpenApiDocsGenerator\Generators\ExampleGenerator;

/**
 * Write Data classes into a temp dir under their own namespace, build them, and return
 * the serialized schemas by name.
 *
 * @param  array<string, string>  $classes  Class name => class body (from `class` on).
 * @return array<string, array<string, mixed>>
 */
function buildDataMapFixture(string $namespace, array $classes, array $errorConfig = []): array
{
    $dir = sys_get_temp_dir() . '/openapi-data-map-' . uniqid();
    mkdir($dir);

    foreach ($classes as $class => $body) {
        file_put_contents($dir . "/{$class}.php", <<<PHP
<?php
namespace DataMapFixture\\{$namespace};
use Langsys\\OpenApiDocsGenerator\\Generators\\Attributes\\DataMap;
use Langsys\\OpenApiDocsGenerator\\Generators\\Attributes\\Description;
use Langsys\\OpenApiDocsGenerator\\Generators\\Attributes\\EnvelopeField;
use Langsys\\OpenApiDocsGenerator\\Generators\\Attributes\\Example;
use Langsys\\OpenApiDocsGenerator\\Generators\\Attributes\\GroupedCollection;
use Langsys\\OpenApiDocsGenerator\\Generators\\Attributes\\Omit;
use Langsys\\OpenApiDocsGenerator\\Generators\\Attributes\\OneOfItemsFrom;
use Spatie\\LaravelData\\Attributes\\DataCollectionOf;
use Spatie\\LaravelData\\Data;
use Spatie\\LaravelData\\DataCollection;
use Langsys\\OpenApiDocsGenerator\\Tests\\ErrorFixtures\\ApiError;
{$body}
PHP);
    }

    foreach (array_keys($classes) as $class) {
        require_once $dir . "/{$class}.php";
    }

    try {
        $schemas = (new DtoSchemaBuilder($dir, new ExampleGenerator([], []), [], $errorConfig))->buildAll();
    } finally {
        array_map('unlink', glob($dir . '/*'));
        rmdir($dir);
    }

    $byName = [];
    foreach ($schemas as $schema) {
        $byName[$schema->schema] = json_decode(json_encode($schema), true);
    }

    return $byName;
}

/** @param  array<string, mixed>  $schema */
function dataMapProperty(array $schema, string $name): array
{
    return $schema['properties'][$name];
}

test('a string map of Data is one object per key, with an example under the attribute key', function () {
    $schemas = buildDataMapFixture('AddressForms', [
        'AddressFormsResource' => <<<'PHP'
class AddressFormsResource extends Data
{
    public function __construct(
        /** @var array<string, AddressFormLanguageResource> */
        #[DataMap('es'), Description('Address forms by language')]
        public array $languages,
        /** @var array<string, AddressFormLocaleResource> */
        #[DataMap('es-cr'), Description('Locales by code')]
        public array $locales,
    ) {}
}
PHP,
        'AddressFormLanguageResource' => <<<'PHP'
class AddressFormLanguageResource extends Data
{
    public function __construct(
        /** @var AddressFormResource[] */
        public array $forms,
    ) {}
}
PHP,
        'AddressFormResource' => <<<'PHP'
class AddressFormResource extends Data
{
    public function __construct(
        #[Example('tu')] public string $code,
        #[Example('informal')] public string $register,
        #[Example('tú')] public string $label,
    ) {}
}
PHP,
        'AddressFormLocaleResource' => <<<'PHP'
class AddressFormLocaleResource extends Data
{
    public function __construct(
        #[Example('es')] public string $language,
        #[Example(['tu', 'vos', 'usted'])] public array $offered,
        /** @var array<string, string> */
        #[Example(['formal' => 'usted', 'informal' => 'vos'])]
        public array $customary,
    ) {}
}
PHP,
    ]);

    expect(dataMapProperty($schemas['AddressForms'], 'languages'))->toEqual([
        'description' => 'Address forms by language',
        'type' => 'object',
        'additionalProperties' => ['$ref' => '#/components/schemas/AddressFormLanguage'],
        'example' => ['es' => ['forms' => [['code' => 'tu', 'register' => 'informal', 'label' => 'tú']]]],
    ])->and(dataMapProperty($schemas['AddressForms'], 'locales'))->toEqual([
        'description' => 'Locales by code',
        'type' => 'object',
        'additionalProperties' => ['$ref' => '#/components/schemas/AddressFormLocale'],
        'example' => ['es-cr' => [
            'language' => 'es',
            'offered' => ['tu', 'vos', 'usted'],
            'customary' => ['formal' => 'usted', 'informal' => 'vos'],
        ]],
    ]);
});

test('a #[DataCollectionOf] collection takes #[DataMap] too', function () {
    $schemas = buildDataMapFixture('Collection', [
        'CatalogData' => <<<'PHP'
class CatalogData extends Data
{
    public function __construct(
        #[DataMap('electronics'), DataCollectionOf(ProductData::class)]
        public DataCollection $products,
    ) {}
}
PHP,
        'ProductData' => <<<'PHP'
class ProductData extends Data
{
    public function __construct(
        #[Example('Laptop')] public string $name,
    ) {}
}
PHP,
    ]);

    expect(dataMapProperty($schemas['CatalogData'], 'products'))->toEqual([
        'type' => 'object',
        'additionalProperties' => ['$ref' => '#/components/schemas/ProductData'],
        'example' => ['electronics' => ['name' => 'Laptop']],
    ]);
});

test('#[GroupedCollection] next to it keeps its list per key and no example', function () {
    $schemas = buildDataMapFixture('Grouped', [
        'ShelfData' => <<<'PHP'
class ShelfData extends Data
{
    public function __construct(
        /** @var array<string, BookData> */
        #[DataMap('fiction')]
        public array $featured,
        /** @var BookData[] */
        #[GroupedCollection('fiction')]
        public array $by_genre,
    ) {}
}
PHP,
        'BookData' => <<<'PHP'
class BookData extends Data
{
    public function __construct(
        #[Example('Dune')] public string $title,
    ) {}
}
PHP,
    ]);

    expect(dataMapProperty($schemas['ShelfData'], 'by_genre'))->toEqual([
        'type' => 'object',
        'additionalProperties' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/BookData']],
    ])->and(dataMapProperty($schemas['ShelfData'], 'featured')['example'])->toBe(['fiction' => ['title' => 'Dune']]);
});

test('a nullable map is nullable', function () {
    $schemas = buildDataMapFixture('Nullable', [
        'OwnerData' => <<<'PHP'
class OwnerData extends Data
{
    public function __construct(
        /** @var array<string, PetData> */
        #[DataMap('rex')]
        public ?array $pets,
    ) {}
}
PHP,
        'PetData' => <<<'PHP'
class PetData extends Data
{
    public function __construct(
        #[Example('dog')] public string $kind,
    ) {}
}
PHP,
    ]);

    expect(dataMapProperty($schemas['OwnerData'], 'pets'))->toMatchArray([
        'nullable' => true,
        'type' => 'object',
        'additionalProperties' => ['$ref' => '#/components/schemas/PetData'],
        'example' => ['rex' => ['kind' => 'dog']],
    ]);
});

test('a map inside a value shows in the outer map\'s example', function () {
    $schemas = buildDataMapFixture('Nested', [
        'OuterData' => <<<'PHP'
class OuterData extends Data
{
    public function __construct(
        /** @var array<string, MiddleData> */
        #[DataMap('a')]
        public array $middles,
    ) {}
}
PHP,
        'MiddleData' => <<<'PHP'
class MiddleData extends Data
{
    public function __construct(
        /** @var array<string, LeafData> */
        #[DataMap('b')]
        public array $leaves,
    ) {}
}
PHP,
        'LeafData' => <<<'PHP'
class LeafData extends Data
{
    public function __construct(
        #[Example('x')] public string $name,
    ) {}
}
PHP,
    ]);

    expect(dataMapProperty($schemas['OuterData'], 'middles')['example'])->toBe(['a' => ['leaves' => ['b' => ['name' => 'x']]]])
        ->and(dataMapProperty($schemas['MiddleData'], 'leaves')['example'])->toBe(['b' => ['name' => 'x']]);
});

test('a map of its own kind stops at one level instead of recursing', function () {
    $schemas = buildDataMapFixture('Tree', [
        'NodeData' => <<<'PHP'
class NodeData extends Data
{
    public function __construct(
        #[Example('root')] public string $name,
        /** @var array<string, NodeData> */
        #[DataMap('child')]
        public array $children,
    ) {}
}
PHP,
    ]);

    expect(dataMapProperty($schemas['NodeData'], 'children')['example'])->toBe(['child' => ['name' => 'root']]);
});

test('a value schema that advertises no example leaves the map without one', function () {
    $schemas = buildDataMapFixture('NoExample', [
        'HolderData' => <<<'PHP'
class HolderData extends Data
{
    public function __construct(
        /** @var array<string, FreeFormData> */
        #[DataMap('k')]
        public array $entries,
    ) {}
}
PHP,
        'FreeFormData' => <<<'PHP'
class FreeFormData extends Data
{
    public function __construct(
        /** @var array<string, mixed> */
        public array $meta,
    ) {}
}
PHP,
    ]);

    expect(dataMapProperty($schemas['HolderData'], 'entries'))->toEqual([
        'type' => 'object',
        'additionalProperties' => ['$ref' => '#/components/schemas/FreeFormData'],
    ]);
});

test('references are followed four deep, so a graph of nested resources stays a bounded size', function () {
    $level = static fn (int $n, ?int $next): string => sprintf(
        "class Level%dData extends Data\n{\n    public function __construct(\n        #[Example('l%d')] public string \$name,%s\n    ) {}\n}",
        $n,
        $n,
        $next === null ? '' : "\n        public ?Level{$next}Data \$next,",
    );

    $schemas = buildDataMapFixture('Deep', [
        'RootData' => <<<'PHP'
class RootData extends Data
{
    public function __construct(
        /** @var array<string, Level1Data> */
        #[DataMap('k')]
        public array $levels,
    ) {}
}
PHP,
        'Level1Data' => $level(1, 2),
        'Level2Data' => $level(2, 3),
        'Level3Data' => $level(3, 4),
        'Level4Data' => $level(4, 5),
        'Level5Data' => $level(5, null),
    ]);

    expect(dataMapProperty($schemas['RootData'], 'levels')['example'])->toBe(['k' => [
        'name' => 'l1',
        'next' => ['name' => 'l2', 'next' => ['name' => 'l3', 'next' => ['name' => 'l4']]],
    ]]);
});

test('a map on an error\'s envelope field gets its example on the Body schema', function () {
    $schemas = buildDataMapFixture('Envelope', [
        'ConflictError' => <<<'PHP'
class ConflictError extends ApiError
{
    public const CODE = 'conflict';
    public const MESSAGE = 'Conflicting entries';
    public const STATUS = 409;

    public function __construct(
        /** @var array<string, EntryData> */
        #[EnvelopeField, DataMap('dup')]
        public array $conflicts,
    ) {}
}
PHP,
        'EntryData' => <<<'PHP'
class EntryData extends Data
{
    public function __construct(
        #[Example('x')] public string $name,
    ) {}
}
PHP,
    ], ['base_class' => \Langsys\OpenApiDocsGenerator\Tests\ErrorFixtures\ApiError::class]);

    expect(dataMapProperty($schemas['ConflictErrorBody'], 'conflicts')['example'])->toBe(['dup' => ['name' => 'x']]);
});

test('of two classes with one schema name, the one holding the map gets its example', function () {
    $write = static function (string $namespace, array $classes): string {
        $dir = sys_get_temp_dir() . '/openapi-data-map-' . uniqid();
        mkdir($dir);
        foreach ($classes as $class => $body) {
            file_put_contents($dir . "/{$class}.php", "<?php\nnamespace DataMapFixture\\{$namespace};\n"
                . "use Langsys\\OpenApiDocsGenerator\\Generators\\Attributes\\DataMap;\n"
                . "use Langsys\\OpenApiDocsGenerator\\Generators\\Attributes\\Example;\n"
                . "use Spatie\\LaravelData\\Data;\n{$body}\n");
            require_once $dir . "/{$class}.php";
        }

        return $dir;
    };
    // Scanned in this order, so the class holding the map is built first.
    $first = $write('SameNameA', [
        'ValueData' => <<<'PHP'
class ValueData extends Data
{
    public function __construct(#[Example('v')] public string $name) {}
}
PHP,
        'LocaleData' => <<<'PHP'
class LocaleData extends Data
{
    public function __construct(
        /** @var array<string, ValueData> */
        #[DataMap('k')]
        public array $map,
    ) {}
}
PHP,
    ]);
    $second = $write('SameNameB', [
        'LocaleData' => <<<'PHP'
class LocaleData extends Data
{
    public function __construct(#[Example('b')] public string $code) {}
}
PHP,
    ]);

    try {
        $schemas = (new DtoSchemaBuilder([$first, $second], new ExampleGenerator([], []), []))->buildAll();
    } finally {
        foreach ([$first, $second] as $dir) {
            array_map('unlink', glob($dir . '/*'));
            rmdir($dir);
        }
    }

    $holder = collect($schemas)->first(fn ($schema) => $schema->schema === 'LocaleData' && $schema->properties[0]->property === 'map');

    expect(json_decode(json_encode($holder), true)['properties']['map']['example'])->toBe(['k' => ['name' => 'v']]);
});

describe('#[DataMap] that does not fit the property fails generation', function () {
    test('without a Data value class', function () {
        expect(fn () => buildDataMapFixture('NoValueClass', [
            'ScalarMapData' => <<<'PHP'
class ScalarMapData extends Data
{
    public function __construct(
        /** @var array<string, string> */
        #[DataMap('k')]
        public array $labels,
    ) {}
}
PHP,
        ]))->toThrow(OpenApiDocsException::class, '#[DataMap] on DataMapFixture\\NoValueClass\\ScalarMapData::$labels documents one Data object per key, but the property names no Data value class; declare it `@var array<string, SomeData>`.');
    });

    test('with #[GroupedCollection]', function () {
        expect(fn () => buildDataMapFixture('WithGrouped', [
            'BothData' => <<<'PHP'
class BothData extends Data
{
    public function __construct(
        /** @var array<string, ItemData> */
        #[DataMap('k'), GroupedCollection('k')]
        public array $items,
    ) {}
}
PHP,
            'ItemData' => <<<'PHP'
class ItemData extends Data
{
    public function __construct(public string $name) {}
}
PHP,
        ]))->toThrow(OpenApiDocsException::class, '#[DataMap] on DataMapFixture\\WithGrouped\\BothData::$items documents one object per key, and #[GroupedCollection] a list per key; keep the one the property holds.');
    });

    test('with #[OneOfItemsFrom]', function () {
        expect(fn () => buildDataMapFixture('WithOneOf', [
            'VariantsData' => <<<'PHP'
class VariantsData extends Data
{
    public function __construct(
        /** @var array<string, ItemData> */
        #[DataMap('k'), OneOfItemsFrom('blocks')]
        public array $items,
    ) {}
}
PHP,
            'ItemData' => <<<'PHP'
class ItemData extends Data
{
    public function __construct(public string $name) {}
}
PHP,
        ]))->toThrow(OpenApiDocsException::class, '#[DataMap] on DataMapFixture\\WithOneOf\\VariantsData::$items documents one object per key, and #[OneOfItemsFrom] a list of variants; keep the one the property holds.');
    });

    test('on a property that takes no map', function () {
        expect(fn () => buildDataMapFixture('NotArray', [
            'ScalarData' => <<<'PHP'
class ScalarData extends Data
{
    public function __construct(
        #[DataMap('k'), DataCollectionOf(ScalarValueData::class)]
        public string $label,
    ) {}
}
PHP,
            'ScalarValueData' => <<<'PHP'
class ScalarValueData extends Data
{
    public function __construct(public string $name) {}
}
PHP,
        ]))->toThrow(OpenApiDocsException::class, '#[DataMap] on DataMapFixture\\NotArray\\ScalarData::$label documents a map, but the property is a `string`; declare it `array` with `@var array<string, SomeData>`.');
    });

    test('on a list docblock', function (string $docblock) {
        $namespace = 'ListDocblock' . md5($docblock);

        expect(fn () => buildDataMapFixture($namespace, [
            'ListData' => <<<PHP
class ListData extends Data
{
    public function __construct(
        /** @var {$docblock} */
        #[DataMap('k')]
        public array \$items,
    ) {}
}
PHP,
            'ListValueData' => <<<'PHP'
class ListValueData extends Data
{
    public function __construct(public string $name) {}
}
PHP,
        ]))->toThrow(OpenApiDocsException::class, "#[DataMap] on DataMapFixture\\{$namespace}\\ListData::\$items documents a string map, but its `@var` declares a list; declare it `@var array<string, SomeData>`.");
    })->with(['ListValueData[]', 'array<int, ListValueData>']);

    test('with the example key \'0\', which would make the example a JSON array', function () {
        expect(fn () => buildDataMapFixture('ZeroKey', [
            'ZeroData' => <<<'PHP'
class ZeroData extends Data
{
    public function __construct(
        /** @var array<string, ZeroValueData> */
        #[DataMap('0')]
        public array $items,
    ) {}
}
PHP,
            'ZeroValueData' => <<<'PHP'
class ZeroValueData extends Data
{
    public function __construct(public string $name) {}
}
PHP,
        ]))->toThrow(OpenApiDocsException::class, "#[DataMap] on DataMapFixture\\ZeroKey\\ZeroData::\$items has the example key '0', which PHP turns into a list index, so the example would be a JSON array; use another key.");
    });

    test('but not on an omitted property', function () {
        $schemas = buildDataMapFixture('Omitted', [
            'HiddenData' => <<<'PHP'
class HiddenData extends Data
{
    public function __construct(
        #[Example('v')] public string $name,
        /** @var array<string, string> */
        #[Omit, DataMap('k')]
        public array $hidden,
    ) {}
}
PHP,
        ]);

        expect($schemas['HiddenData']['properties'])->not->toHaveKey('hidden');
    });
});
