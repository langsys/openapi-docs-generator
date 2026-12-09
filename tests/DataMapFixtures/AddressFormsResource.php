<?php

namespace Langsys\OpenApiDocsGenerator\Tests\DataMapFixtures;

use Langsys\OpenApiDocsGenerator\Generators\Attributes\DataMap;
use Langsys\OpenApiDocsGenerator\Generators\Attributes\Description;
use Spatie\LaravelData\Data;

class AddressFormsResource extends Data
{
    public function __construct(
        /** @var array<string, AddressFormLocaleResource> */
        #[DataMap('es-cr'), Description('Locales by code')]
        public array $locales,
    ) {
    }
}
