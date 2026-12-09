<?php

namespace Langsys\OpenApiDocsGenerator\Tests\DataMapOverrideFixtures;

use OpenApi\Attributes as OA;

/** A hand-written `AddressFormLocale`, which the document keeps over the DTO-built one. */
#[OA\Schema(
    schema: 'AddressFormLocale',
    properties: [new OA\Property(property: 'code', type: 'string', example: 'fr-ca')],
)]
class HandWrittenLocaleSchema
{
}
