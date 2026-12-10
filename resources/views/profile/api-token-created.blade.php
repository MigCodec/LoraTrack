@extends('layouts.app')

@section('title', 'Token generado')
@section('heading', 'Token generado')

@section('content')
    <section class="panel max-w-2xl space-y-4 p-5" aria-label="Token generado">
        <p class="text-sm">Copia el token ahora. Solo se muestra en esta pantalla.</p>
        <label class="field-label">Token de API
            <input class="field-input font-mono" type="text" readonly value="{{ $secret }}" autocomplete="off" spellcheck="false">
        </label>
        <p class="text-sm text-slate-600">En tus solicitudes, envíalo como <code>Authorization: Bearer &lt;token&gt;</code>.</p>
        <a class="btn-primary" href="{{ route('profile.api-tokens.index') }}">Volver a mis tokens</a>
    </section>
@endsection
