@extends('layouts.app')

@section('title', 'Pañol · Inventario Institucional')

@section('content')
<section class="panol-page">
    <div class="panol-breadcrumb" aria-label="Ruta de navegación"><ol><li><a href="{{ route('dashboard') }}">Inventario</a></li><li aria-current="page">Pañol</li></ol></div>
    <div class="panol-heading"><div><span class="panol-eyebrow">Inventario · Pañol</span><h1>{{ $panoles->isEmpty() ? 'Sin acceso a un pañol' : (request()->boolean('selector') ? 'Cambiar pañol' : 'Selecciona un pañol') }}</h1><p>{{ $panoles->isEmpty() ? 'Solicita una membresía activa al administrador del sistema.' : 'Solo aparecen los espacios activos a los que tienes acceso.' }}</p></div></div>
    <div class="row g-3">
        @forelse($memberships as $membership)
            @php($panol = $membership->panol)
            @php($destination = $membership->puede_operar_prestamos ? 'Mostrador' : 'Catálogo')
            <div class="col-md-6 col-xl-4"><form method="POST" action="{{ route('panoles.context.select') }}" class="panol-review-card panol-context-card h-100">@csrf<input type="hidden" name="panol_id" value="{{ $panol->id }}"><span class="panol-eyebrow">{{ $destination }}</span><h2 class="mt-2">{{ $panol->nombre }}</h2><p class="text-body-secondary">{{ $membership->puede_operar_prestamos ? 'Acceso operativo' : 'Solo consulta' }}</p><button class="btn btn-outline-primary mt-2" type="submit">{{ $membership->puede_operar_prestamos ? 'Abrir Mostrador' : 'Abrir Catálogo' }} <i class="bi bi-arrow-right ms-1" aria-hidden="true"></i></button></form></div>
        @empty
            <div class="col-12"><div class="panol-review-card text-body-secondary">No hay pañoles activos disponibles para tu perfil.</div><a class="btn btn-link mt-2" href="{{ route('dashboard') }}">Volver al inicio</a></div>
        @endforelse
    </div>
</section>
@endsection
