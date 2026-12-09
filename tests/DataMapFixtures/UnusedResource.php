<?php

namespace Langsys\OpenApiDocsGenerator\Tests\DataMapFixtures;

use Langsys\OpenApiDocsGenerator\Generators\Attributes\Example;
use Spatie\LaravelData\Data;

/** Referenced by no operation, so pruning removes it. */
class UnusedResource extends Data
{
    public function __construct(
        #[Example('x')]
        public string $name,
    ) {
    }
}
