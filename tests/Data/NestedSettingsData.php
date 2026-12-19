<?php

namespace Langsys\OpenApiDocsGenerator\Tests\Data;

use Spatie\LaravelData\Data;

class NestedSettingsData extends Data
{
    public function __construct(
        public string $mode,
        public int $limit = 5,
    ) {}
}
