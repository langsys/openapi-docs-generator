<?php

namespace Langsys\OpenApiDocsGenerator\Tests\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;

class NestedRowsRequest extends Data
{
    public function __construct(
        #[DataCollectionOf(NestedRowData::class)]
        public DataCollection $rows,
        public NestedSettingsData $settings,
    ) {}
}
