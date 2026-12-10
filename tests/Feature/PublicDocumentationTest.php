<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Positioning\PositionExport;
use Tests\TestCase;

class PublicDocumentationTest extends TestCase
{
    public function test_public_documentation_index_lists_stable_downloads(): void
    {
        $this->get(route('docs.index'))
            ->assertOk()
            ->assertSee('LoraTrack Documentation')
            ->assertSee('Document version '.trim(file_get_contents(base_path('docs/VERSION'))))
            ->assertSee('Customer Technical and User Guide')
            ->assertSee('Production Infrastructure and Operations Guide')
            ->assertSee('System Component Architecture')
            ->assertSee('Production Deployment Architecture')
            ->assertSee(route('docs.download', 'technical'), false)
            ->assertSee(route('docs.download', 'deployment'), false)
            ->assertSee(route('docs.api'), false)
            ->assertSee(route('docs.openapi'), false)
            ->assertSee(route('docs.diagram', 'system-architecture'), false)
            ->assertSee(route('docs.diagram', 'production-deployment'), false);
    }

    public function test_swagger_exposes_catalog_inventory_and_map_operations_without_customer_data(): void
    {
        $this->get(route('docs.api'))
            ->assertOk()
            ->assertSee('swagger-ui-bundle.js', false)
            ->assertSee('data-schema-url="/docs/openapi.json"', false)
            ->assertSee('Iniciar sesión')
            ->assertSee('Authorize');

        $response = $this->getJson(route('docs.openapi'))->assertOk()
            ->assertJsonPath('openapi', '3.0.3')
            ->assertJsonPath('info.version', trim(file_get_contents(base_path('docs/VERSION'))))
            ->assertJsonPath('components.securitySchemes.BrowserSession.name', config('session.cookie'));

        $paths = $response->json('paths');
        $this->assertSame('exportPositions', $paths['/api/v1/positions']['get']['operationId']);
        $this->assertCount(8, $paths);
        foreach ([
            '/api/v1/catalog/skus' => 'listSkus',
            '/api/v1/assets' => 'listAssets',
            '/api/v1/devices' => 'listDevices',
            '/api/v1/floor-plans' => 'listFloorPlans',
            '/api/v1/floor-plans/{floorPlan}/map' => 'getFloorMap',
            '/api/v1/assets/{asset}/track' => 'getAssetTrack',
            '/api/v1/meraki-access-points' => 'listMerakiAccessPoints',
        ] as $path => $operationId) {
            $this->assertSame($operationId, $paths[$path]['get']['operationId']);
            $this->assertSame([['BrowserSession' => []], ['PersonalToken' => []]], $paths[$path]['get']['security']);
        }
        $this->assertSame(PositionExport::COLUMNS, array_keys($response->json('components.schemas.Position.properties')));
    }

    public function test_public_documentation_can_be_downloaded_as_pdf(): void
    {
        $response = $this->get(route('docs.download', 'technical'));

        $response->assertOk();
        $response->assertHeader('content-type', 'application/pdf');
        $response->assertDownload('LoraTrack-Technical-Documentation.pdf');

        $this->get(route('docs.download', 'deployment'))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf')
            ->assertDownload('LoraTrack-Deployment-Guide.pdf');
    }

    public function test_unknown_document_is_not_exposed(): void
    {
        $this->get('/docs/../../.env/download')->assertNotFound();
        $this->get('/docs/internal/download')->assertNotFound();
        $this->get('/docs/diagrams/internal')->assertNotFound();
    }

    public function test_public_uml_diagram_can_be_viewed(): void
    {
        $this->get(route('docs.diagram', 'system-architecture'))
            ->assertOk()
            ->assertHeader('content-type', 'image/svg+xml; charset=UTF-8')
            ->assertHeader('x-content-type-options', 'nosniff');

        $this->get(route('docs.diagram', 'production-deployment'))
            ->assertOk()
            ->assertHeader('content-type', 'image/svg+xml; charset=UTF-8');
    }
}
