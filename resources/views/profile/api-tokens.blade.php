@extends('layouts.app')

@section('title', 'Mis tokens de API')
@section('heading', 'Mis tokens de API')

@section('content')
    <section class="panel mb-6" aria-labelledby="create-token">
        <div class="panel-header">
            <div>
                <h2 id="create-token" class="panel-title">Generar token</h2>
                <p class="panel-subtitle">Organización activa: {{ app(App\Tenancy\OrganizationContext::class)->organization()->name }}</p>
            </div>
            <a class="action-link" href="{{ route('docs.api') }}">Abrir Swagger</a>
        </div>
        @if($errors->any())
            <ul class="mb-3 bg-red-50 p-4 text-sm text-red-700" role="alert">
                @foreach($errors->all() as $message)
                    <li>{{ $message }}</li>
                @endforeach
            </ul>
        @endif
        @if($permissions)
            <form method="POST" action="{{ route('profile.api-tokens.store') }}" class="grid max-w-2xl gap-4 p-5">
                @csrf
                <label class="field-label">Nombre
                    <input class="field-input" name="name" value="{{ old('name') }}" required maxlength="100" placeholder="Ej. Exportación de bodega">
                </label>
                <label class="field-label">Fecha de vencimiento
                    <input class="field-input" name="expires_at" type="date" value="{{ old('expires_at') }}" min="{{ now()->toDateString() }}" aria-describedby="token-expiration-help">
                    <span id="token-expiration-help" class="mt-1 block text-xs text-slate-500">Déjala vacía para generar un token sin vencimiento.</span>
                </label>
                <fieldset class="grid gap-3 rounded-lg border border-slate-200 p-3">
                    <legend class="px-1 text-sm font-semibold">Permisos de la API</legend>
                    @foreach($permissions as $permission => $label)
                        <label class="flex items-start gap-2 text-sm">
                            <input type="checkbox" class="mt-1" name="permissions[]" value="{{ $permission }}" @checked(in_array($permission, (array) old('permissions', $errors->any() ? [] : array_keys($permissions)), true))>
                            <span>{{ $label }}</span>
                        </label>
                    @endforeach
                </fieldset>
                <div><button class="btn-primary" type="submit">Generar token</button></div>
            </form>
        @else
            <p class="p-5 text-sm text-slate-500">Tu rol no tiene permisos de consulta para la API.</p>
        @endif
    </section>

    <section class="panel" aria-labelledby="token-list">
        <div class="panel-header"><h2 id="token-list" class="panel-title">Tokens de esta organización</h2></div>
        @if($tokens->isEmpty())
            <p class="empty-state">Todavía no tienes tokens en esta organización.</p>
        @else
            <ul class="divide-y divide-slate-200">
                @foreach($tokens as $token)
                    <li class="flex flex-wrap items-start justify-between gap-3 p-5">
                        <div class="min-w-0">
                            <h3 class="break-words font-semibold">{{ $token->name }}</h3>
                            <p class="mt-1 text-sm text-slate-600">
                                @if($token->expires_at?->isPast())
                                    Vencido el {{ $token->expires_at->format('d/m/Y') }}
                                @elseif($token->expires_at)
                                    Vence el {{ $token->expires_at->format('d/m/Y') }}
                                @else
                                    Sin vencimiento
                                @endif
                            </p>
                            <ul class="mt-1 text-xs text-slate-500">
                                @foreach($token->permissions as $permission)
                                    <li>{{ App\Models\ApiAccessToken::PERMISSIONS[$permission] ?? $permission }}</li>
                                @endforeach
                            </ul>
                        </div>
                        <form method="POST" action="{{ route('profile.api-tokens.destroy', $token->id) }}">
                            @csrf @method('DELETE')
                            <button type="submit" class="btn-secondary" aria-label="Revocar {{ $token->name }}">Revocar</button>
                        </form>
                    </li>
                @endforeach
            </ul>
            <div class="p-4">{{ $tokens->links() }}</div>
        @endif
    </section>
@endsection
