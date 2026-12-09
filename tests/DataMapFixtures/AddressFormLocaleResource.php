<?php

namespace Langsys\OpenApiDocsGenerator\Tests\DataMapFixtures;

use Langsys\OpenApiDocsGenerator\Generators\Attributes\Example;
use Spatie\LaravelData\Data;

/** Referenced only through the map's `additionalProperties`. */
class AddressFormLocaleResource extends Data
{
    public function __construct(
        #[Example('es')]
        public string $language,
        #[Example(['tu', 'vos', 'usted'])]
        public array $offered,
    ) {
    }
}
