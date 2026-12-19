<?php

namespace Langsys\OpenApiDocsGenerator\Tests\Data;

use Spatie\LaravelData\Data;

class NestedRowData extends Data
{
    public function __construct(
        public string $text,
        public ?string $note = null,
    ) {}
}
