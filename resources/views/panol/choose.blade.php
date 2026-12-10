@extends('layouts.app')

@section('title', 'Pañol · Inventario Institucional')

@section('content')
<section class="panol-page">
    <div class="panol-heading"><div><span class="panol-eyebrow">Inventario · Pañol</span><h1>Selecciona un pañol</h1><p>Solo aparecen los espacios a los que tienes acceso.</p></div></div>
    <div class="row g-3">
        @forelse($panoles as $panol)
            <div class="col-md-6 col-xl-4"><a class="panol-review-card d-block h-100 text-decoration-none" href="{{ route('panoles.catalog', $panol) }}"><span class="panol-eyebrow">Catálogo</span><h2 class="mt-2">{{ $panol->nombre }}</h2><span class="btn btn-outline-primary mt-2">Abrir pañol <i class="bi bi-arrow-right ms-1" aria-hidden="true"></i></span></a></div>
        @empty
            <div class="col-12"><div class="panol-review-card text-body-secondary">No tienes membresía de consulta en un pañol activo.</div></div>
        @endforelse
    </div>
</section>
@endsection
