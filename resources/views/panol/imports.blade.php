@extends('layouts.app')

@section('title', 'Carga inicial · Pañol')

@section('content')
@php($statusLabels = ['needs_review' => 'En revisión', 'ready' => 'Listo para confirmar', 'blocked' => 'Bloqueado', 'confirmed' => 'Confirmado'])
<section class="panol-page">
    <div class="panol-heading"><div><span class="panol-eyebrow">{{ $panol->nombre }}</span><h1>Carga inicial</h1><p>La vista previa revisa el archivo y no modifica existencias.</p></div><a class="btn btn-outline-primary" href="{{ route('panoles.catalog', $panol) }}"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Volver al catálogo</a></div>
    <div class="panol-toolbar"><nav class="panol-tabs" aria-label="Secciones de Pañol"><a href="{{ route('panoles.catalog', $panol) }}">Catálogo</a><a href="{{ route('panoles.imports.index', $panol) }}" aria-current="page">Carga inicial</a></nav></div>
    @can('panol.importar', $panol)
        <form method="POST" enctype="multipart/form-data" action="{{ route('panoles.imports.preview', $panol) }}" class="panol-upload mb-4" aria-describedby="panol-file-help">
            @csrf
            <div><label class="form-label fw-bold" for="archivo">Archivo XLSX aprobado</label><input class="form-control" type="file" id="archivo" name="archivo" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required aria-describedby="panol-file-help">@error('archivo')<div class="text-danger mt-1" role="alert">{{ $message }}</div>@enderror<span id="panol-file-help" class="panol-subtle">Máximo 10 MB. La carga se conserva en almacenamiento privado.</span></div>
            <button class="btn btn-primary" type="submit"><i class="bi bi-eye me-1" aria-hidden="true"></i>Preparar vista previa</button>
        </form>
    @endcan
    <div class="panol-card">
        <div class="panol-card-header"><div><h2>Importaciones recientes</h2><p>Estado y resultados de las cargas de este pañol.</p></div></div>
        <div class="panol-table-wrap"><table class="table panol-table"><thead><tr><th>Archivo</th><th>Estado</th><th>Filas</th><th>Preparó</th><th>Fecha</th><th></th></tr></thead><tbody>
            @forelse($imports as $import)
                <tr><td>{{ $import->archivo_nombre }}</td><td><span class="panol-pill {{ $import->estado === 'blocked' ? 'is-blocked' : ($import->estado !== 'confirmed' ? 'is-warning' : '') }}">{{ $statusLabels[$import->estado] ?? 'En revisión' }}</span></td><td>{{ $import->filas_total }}</td><td>{{ $import->creator?->name ?? '—' }}</td><td>{{ $import->created_at?->format('d-m-Y H:i') }}</td><td><a class="btn btn-outline-primary" href="{{ route('panoles.imports.show', [$panol, $import->uuid]) }}">Abrir revisión</a></td></tr>
            @empty
                <tr><td colspan="6" class="text-center text-body-secondary py-4">Todavía no hay cargas para este pañol.</td></tr>
            @endforelse
        </tbody></table></div>{{ $imports->links() }}
    </div>
</section>
@endsection
