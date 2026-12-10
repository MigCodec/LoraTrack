<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>API v1 · LoraTrack</title>
    <link rel="stylesheet" href="{{ asset('css/app.css') }}">
    <link rel="stylesheet" href="{{ asset('vendor/swagger-ui/5.36.0/swagger-ui.css') }}">
    <script defer src="{{ asset('vendor/swagger-ui/5.36.0/swagger-ui-bundle.js') }}"></script>
    <script defer src="{{ asset('js/api-docs.js') }}?v={{ filemtime(public_path('js/api-docs.js')) }}"></script>
</head>
<body class="min-h-screen bg-slate-50">
    <header class="border-b border-slate-200 bg-white px-5 py-4">
        <nav class="flex flex-wrap items-center gap-3" aria-label="Documentación">
            <a class="btn-secondary" href="{{ route('docs.index') }}">Volver a documentación</a>
            <a class="action-link" href="{{ route('docs.openapi') }}">OpenAPI JSON</a>
            @auth
                <a class="action-link" href="{{ route('profile.api-tokens.index') }}">Mis tokens de API</a>
                <a class="btn-primary" href="{{ route('api.positions.index', ['format' => 'csv']) }}">Descargar CSV de los últimos 7 días</a>
            @else
                <a class="btn-primary" href="{{ route('login') }}">Iniciar sesión</a>
            @endauth
        </nav>
        <p class="mt-2 text-sm text-slate-600">Puedes usar tu sesión o pulsar <strong>Authorize</strong> e ingresar un token personal.</p>
    </header>
    <main id="swagger-ui" data-schema-url="{{ route('docs.openapi', absolute: false) }}" aria-label="Swagger de la API de LoraTrack"></main>
</body>
</html>
