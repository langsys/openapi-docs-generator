<?php

namespace Langsys\OpenApiDocsGenerator\Tests\DataMapFixtures;

use OpenApi\Attributes as OA;

#[OA\Info(title: 'Data map fixtures', version: '1.0.0')]
class DataMapController
{
    #[OA\Get(
        path: '/api/address-forms',
        responses: [new OA\Response(response: 200, description: 'OK', content: new OA\JsonContent(ref: '#/components/schemas/AddressFormsResponse'))],
    )]
    public function index(): void
    {
    }
}
