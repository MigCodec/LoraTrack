@extends('layouts.app')

@section('title', 'Activos')
@section('heading', 'Activos rastreados')

@if($mobility === 'static')
    @push('styles')
        <link rel="stylesheet" href="{{ asset('css/static-stock.css') }}?v={{ filemtime(public_path('css/static-stock.css')) }}">
    @endpush
@endif

@section('content')
    <section class="panel">
        <div class="panel-header flex-wrap gap-3">
            <div>
                <h2 class="panel-title">{{ $mobility === 'mobile' ? 'Activos móviles' : 'Activos estáticos' }}</h2>
                <p class="panel-subtitle">{{ $mobility === 'static' ? 'Existencias por beacon vinculado y ubicación en bodega' : 'Instancias rastreables vinculadas a beacons o trackers' }}</p>
            </div>
            <div class="flex gap-2">
                <a class="{{ $mobility === 'mobile' ? 'btn-primary' : 'btn-secondary' }}" href="{{ route('assets.index', ['mobility' => 'mobile']) }}">Móviles</a>
                <a class="{{ $mobility === 'static' ? 'btn-primary' : 'btn-secondary' }}" href="{{ route('assets.index', ['mobility' => 'static']) }}">Estáticos</a>
                @if(auth()->user()->hasPermission('assets.manage'))
                    <a class="btn-secondary" href="{{ route('assets.create', ['mobility' => $mobility]) }}">Nuevo activo</a>
                @endif
            </div>
        </div>

        @if($assets->isEmpty())
            <div class="empty-state">No hay activos registrados todavía.</div>
        @else
            <div class="table-wrap">
                <table class="data-table{{ $mobility === 'static' ? ' static-stock-table' : '' }}" role="table">
                    <thead>
                        <tr>
                            <th>Activo</th>
                            <th>SKU</th>
                            @if($mobility === 'static')
                                <th>Existencias</th>
                                <th>Distribución por ubicación</th>
                            @else
                                <th>Serial</th>
                                <th>Dispositivo</th>
                                <th>Ubicación</th>
                            @endif
                            <th>Última señal</th>
                            <th>Estado</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($assets as $asset)
                            <tr>
                                <td>
                                    <div class="flex items-center gap-3">
                                        @if($asset->photo_path)
                                            <img class="h-11 w-11 rounded-lg border border-slate-200 object-cover" src="{{ route('assets.photo', $asset) }}" alt="">
                                        @endif
                                        <div>
                                            <a class="font-semibold text-brand-primary" href="{{ route('assets.edit', $asset) }}">{{ $asset->name }}</a>
                                            <br>
                                            <span class="text-xs text-slate-400">{{ $asset->asset_tag }}</span>
                                            <br>
                                            <a class="action-link text-xs" href="{{ route('assets.track', $asset) }}">Ver recorrido</a>
                                        </div>
                                    </div>
                                </td>
                                <td data-label="SKU">{{ $asset->sku?->code ?? '—' }}</td>
                                @if($mobility === 'static')
                                    @php($stock = $staticStock[$asset->id])
                                    <td data-label="Existencias"><strong class="text-lg" aria-label="{{ $stock['total'] }} {{ $stock['total'] === 1 ? 'existencia' : 'existencias' }}">{{ $stock['total'] }}</strong></td>
                                    <td data-label="Ubicación">
                                        @forelse($stock['locations'] as $stockLocation)
                                            <div class="mb-1">
                                                <strong>{{ $stockLocation['count'] }} ×</strong>
                                                @if($stockLocation['plan'])
                                                    <a class="action-link" href="{{ route('map.index', ['plan' => $stockLocation['plan']]) }}">{{ $stockLocation['label'] }}</a>
                                                @else
                                                    {{ $stockLocation['label'] }}
                                                @endif
                                                @if($stockLocation['estimated'])
                                                    <span class="text-xs text-slate-500">· estimada</span>
                                                @endif
                                            </div>
                                        @empty
                                            <span class="text-slate-500">Sin beacons vinculados</span>
                                        @endforelse
                                    </td>
                                @else
                                    <td>{{ $asset->serial_number ?? '—' }}</td>
                                    <td>{{ $asset->deviceAssignments->first()?->device?->name ?? 'Sin asignar' }}</td>
                                    <td>
                                        @if($position = $asset->latestPosition)
                                            <strong class="block text-sm">{{ $position->zone?->name ?? $position->floorPlan?->name ?? 'Plano sin zona' }}</strong>
                                            <span class="block text-xs text-slate-500">X {{ number_format((float) $position->x, 2) }} m · Y {{ number_format((float) $position->y, 2) }} m · ±{{ number_format((float) $position->accuracy_meters, 2) }} m</span>
                                            @if($position->floorPlan)
                                                <a class="action-link text-xs" href="{{ route('map.index', ['plan' => $position->floor_plan_id]) }}">Ver en mapa</a>
                                            @endif
                                        @else
                                            <span class="text-sm text-amber-700">Sin ubicación calculada</span>
                                            <span class="block text-xs text-slate-400">Requiere observaciones BLE y al menos dos referencias activas.</span>
                                        @endif
                                    </td>
                                @endif
                                @php($lastSeenAt = \App\Support\TelemetryTimestamp::forDisplay($asset->last_seen_at ?? $asset->latestPosition?->telemetryEvent?->observed_at ?? $asset->latestPosition?->telemetryEvent?->received_at))
                                <td class="whitespace-nowrap" data-label="Última señal">
                                    @if($lastSeenAt)
                                        <time datetime="{{ $lastSeenAt->toIso8601String() }}" title="{{ $lastSeenAt->format('d/m/Y H:i:s') }}">{{ $lastSeenAt->diffForHumans() }}</time>
                                        <span class="block text-xs text-slate-400">{{ $lastSeenAt->format('d/m/Y H:i:s') }}</span>
                                    @else
                                        <span class="text-slate-400">Nunca</span>
                                    @endif
                                </td>
                                <td data-label="Estado"><span class="status-badge">{{ ucfirst($asset->status) }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="border-t border-slate-100 p-4">{{ $assets->links() }}</div>
        @endif
    </section>
@endsection
