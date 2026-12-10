<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Requests\InventoryApiRequest;
use App\Models\Asset;
use App\Models\Device;
use App\Models\FloorPlan;
use App\Models\Sku;
use App\Tenancy\OrganizationContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

class InventoryController
{
    public function __construct(private readonly OrganizationContext $context) {}

    public function assets(InventoryApiRequest $request): JsonResponse
    {
        $term = $this->pattern($request);
        $query = Asset::query()->with('sku:id,code')->where('status', '!=', 'archived')
            ->select(['id', 'name', 'asset_tag', 'sku_id', 'mobility', 'status', 'last_seen_at'])
            ->when($term !== null, fn (Builder $query) => $query->where(fn (Builder $search) => $search
                ->whereRaw("name LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("asset_tag LIKE ? ESCAPE '!'", [$term])
                ->orWhereHas('sku', fn (Builder $sku) => $sku->whereRaw("code LIKE ? ESCAPE '!'", [$term]))));

        return $this->page($request, $query, fn (Asset $asset): array => [
            'id' => $asset->id,
            'name' => $asset->name,
            'asset_tag' => $asset->asset_tag,
            'sku' => $asset->sku?->code,
            'mobility' => $asset->mobility,
            'status' => $asset->status,
            'last_seen_at' => $asset->last_seen_at?->toImmutable()->utc()->toIso8601String(),
        ]);
    }

    public function skus(InventoryApiRequest $request): JsonResponse
    {
        $term = $this->pattern($request);
        $query = Sku::query()->with('product:id,name')
            ->select(['id', 'product_id', 'code', 'name', 'base_unit', 'status'])
            ->when($term !== null, fn (Builder $query) => $query->where(fn (Builder $search) => $search
                ->whereRaw("code LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("name LIKE ? ESCAPE '!'", [$term])
                ->orWhereHas('product', fn (Builder $product) => $product->whereRaw("name LIKE ? ESCAPE '!'", [$term]))));

        return $this->page($request, $query, fn (Sku $sku): array => [
            'id' => $sku->id,
            'code' => $sku->code,
            'name' => $sku->name,
            'product_id' => $sku->product_id,
            'product_name' => $sku->product?->name,
            'base_unit' => $sku->base_unit,
            'status' => $sku->status,
        ]);
    }

    public function devices(InventoryApiRequest $request): JsonResponse
    {
        $term = $this->pattern($request);
        $query = Device::query()->select(['id', 'name', 'identifier', 'type', 'model', 'status', 'last_seen_at'])
            ->when($term !== null, fn (Builder $query) => $query->where(fn (Builder $search) => $search
                ->whereRaw("name LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("identifier LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("model LIKE ? ESCAPE '!'", [$term])));

        return $this->page($request, $query, fn (Device $device): array => [
            'id' => $device->id,
            'name' => $device->name,
            'identifier' => $device->identifier,
            'type' => $device->type,
            'model' => $device->model,
            'status' => $device->status,
            'last_seen_at' => $device->last_seen_at?->toImmutable()->utc()->toIso8601String(),
        ]);
    }

    public function floorPlans(InventoryApiRequest $request): JsonResponse
    {
        $term = $this->pattern($request);
        $query = FloorPlan::query()->with('location:id,name')->where('is_active', true)
            ->select(['id', 'location_id', 'name', 'view_mode', 'width_meters', 'height_meters', 'depth_meters'])
            ->when($term !== null, fn (Builder $query) => $query->where(fn (Builder $search) => $search
                ->whereRaw("name LIKE ? ESCAPE '!'", [$term])
                ->orWhereHas('location', fn (Builder $location) => $location->whereRaw("name LIKE ? ESCAPE '!'", [$term]))));

        return $this->page($request, $query, fn (FloorPlan $plan): array => [
            'id' => $plan->id,
            'name' => $plan->name,
            'location_id' => $plan->location_id,
            'location_name' => $plan->location?->name,
            'view_mode' => $plan->view_mode,
            'width_meters' => (float) $plan->width_meters,
            'height_meters' => (float) $plan->height_meters,
            'depth_meters' => $plan->depth_meters === null ? null : (float) $plan->depth_meters,
        ]);
    }

    private function pattern(InventoryApiRequest $request): ?string
    {
        $term = trim((string) $request->validated('q', ''));

        return $term === '' ? null : '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
    }

    private function page(InventoryApiRequest $request, Builder $query, callable $serialize): JsonResponse
    {
        $organizationId = $this->context->id();
        abort_unless($organizationId, 403);
        $page = $query->where('organization_id', $organizationId)->orderBy('id')
            ->simplePaginate((int) $request->validated('per_page', 50));

        return response()->json([
            'data' => $page->getCollection()->map($serialize)->values(),
            'next_page' => $page->hasMorePages() ? $page->currentPage() + 1 : null,
        ], headers: ['Cache-Control' => 'private, no-store']);
    }
}
