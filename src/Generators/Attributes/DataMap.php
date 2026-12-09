<?php

namespace Langsys\OpenApiDocsGenerator\Generators\Attributes;

use Attribute;

/**
 * Marks a string map of Data objects (`@var array<string, SomeData>`, or a
 * `#[DataCollectionOf]` collection) whose every key holds ONE object of the value
 * class: documented as an object whose `additionalProperties` is the value's schema,
 * with an example under `exampleKey` built from that schema's own examples.
 * `#[GroupedCollection]` is the map whose every key holds a list.
 */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
class DataMap extends OpenApiAttribute
{
    public function __construct(
        public string $exampleKey,
    ) {
    }
}
