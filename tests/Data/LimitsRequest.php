<?php

namespace Langsys\OpenApiDocsGenerator\Tests\Data;

use Spatie\LaravelData\Attributes\Validation\Between;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Size;
use Spatie\LaravelData\Data;

class LimitsRequest extends Data
{
    public function __construct(
        #[Min(5), Max(100)]
        public string $name,
        #[Between(1, 500)]
        public int $records_per_page,
        #[Between(0.5, 2.5)]
        public float $multiplier,
        #[Max(10)]
        public array $tags,
        #[Size(2)]
        public ?string $country = null,
        #[Max(3)]
        public ?ExampleEnum $status = null,
    ) {}
}
