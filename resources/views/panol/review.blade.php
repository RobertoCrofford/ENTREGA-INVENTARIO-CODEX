@extends('layouts.app')

@section('title', 'Revisión de importación · Pañol')

@section('content')
@php
    $labels = [
        'missing_location' => 'Falta la ubicación física.',
        'missing_material' => 'Falta categoría o modelo del material.',
        'formula_identifier' => 'El identificador se obtuvo de una fórmula.',
        'formula_data' => 'Hay una fórmula en un campo del libro.',
        'precision_doubt' => 'El identificador numérico puede haber perdido precisión.',
        'numeric_identifier' => 'Confirma que el identificador numérico conserva el valor original.',
        'duplicate_institution_code' => 'El código institucional se repite en el archivo.',
        'duplicate_catalog_code' => 'El código institucional ya identifica otra unidad del catálogo.',
        'serial_repeated_with_code' => 'Serial repetido; valida que los códigos institucionales identifiquen unidades distintas.',
        'serial_collision_without_code' => 'Serial repetido sin código; corrige el archivo y asigna un identificador explícito.',
        'ambiguous_asset_match' => 'Hay más de una posible coincidencia institucional.',
        'institutional_match_review' => 'Valida identidad y custodia de la coincidencia institucional.',
        'asset_link_collision' => 'La coincidencia ya está vinculada a otra unidad o fila.',
        'existing_unit_change' => 'Los datos difieren de una unidad ya registrada.',
        'existing_stock_change' => 'El saldo actual difiere del lote; decide conservarlo sin sobrescribirlo.',
        'field_too_long' => 'Un campo supera el límite admitido.',
    ];
    $resultLabels = ['accepted' => 'Aceptada', 'review' => 'En revisión', 'blocked' => 'Bloqueada', 'match_pending' => 'Pendiente de identidad'];
    $statusLabels = ['needs_review' => 'En revisión', 'ready' => 'Listo para confirmar', 'blocked' => 'Bloqueado', 'confirmed' => 'Confirmado'];
    $isReady = $import->estado === 'ready';
    $quantityGroups = $import->rows->filter(fn ($row) => $row->clave_grupo !== null)->groupBy('clave_grupo')->map(function ($group) {
        $first = $group->first();
        $conditions = $group->groupBy(fn ($row) => trim((string) ($row->datos_json['Estado'] ?? '')) ?: 'Sin estado informado')
            ->map(fn ($rows, $condition) => $rows->count().' × '.$condition)->implode(' · ');

        return (object) [
            'material' => collect([$first->datos_json['Categoria'] ?? '', $first->datos_json['Marca'] ?? '', $first->datos_json['Modelo'] ?? ''])->filter()->implode(' · '),
            'ubicacion' => $first->datos_json['Bodega'] ?? 'Sin ubicación',
            'cantidad' => $group->count(),
            'condiciones' => $conditions,
            'origenes' => $group->map(fn ($row) => $row->hoja.' · fila '.$row->fila)->implode(', '),
        ];
    });
@endphp
<section class="panol-page">
    <div class="panol-heading"><div><span class="panol-eyebrow">{{ $panol->nombre }} · Carga inicial</span><h1>Revisión de importación</h1><p>{{ $import->archivo_nombre }} · {{ $import->filas_total }} filas</p></div><div class="d-flex gap-2 flex-wrap"><a class="btn btn-outline-secondary" href="{{ route('panoles.imports.index', $panol) }}">Volver a cargas</a>@can('panol.descargar', $panol)<a class="btn btn-outline-primary" href="{{ route('panoles.imports.original', [$panol, $import->uuid]) }}"><i class="bi bi-download me-1" aria-hidden="true"></i>Descargar original</a>@endcan</div></div>

    @if($import->estado !== 'confirmed')<div class="panol-alert" role="status" aria-live="polite"><strong>{{ $isReady ? 'Lote listo para confirmar' : 'El lote requiere revisión' }}</strong> · Esta vista previa no alteró los saldos existentes.</div>@endif
    @error('revision')<div class="alert alert-danger" role="alert">{{ $message }}</div>@enderror
    <div class="panol-review-layout">
        <div class="panol-review-card">
            <div class="d-flex justify-content-between align-items-start gap-3 flex-wrap mb-3"><div><h2 class="mb-1">Filas del archivo</h2><span class="panol-subtle">{{ $import->filas_aceptadas }} aceptadas · {{ $import->filas_revision }} en revisión · {{ $import->filas_bloqueadas }} bloqueadas</span></div><span class="panol-pill {{ $import->estado === 'blocked' ? 'is-blocked' : ($import->estado !== 'ready' && $import->estado !== 'confirmed' ? 'is-warning' : '') }}">{{ $statusLabels[$import->estado] ?? 'En revisión' }}</span></div>
            @if($quantityGroups->isNotEmpty())
                <section class="panol-group-proposal mb-3" aria-label="Propuesta de existencias agrupadas">
                    <h3>Propuesta de cantidades · {{ $quantityGroups->count() }} grupo(s)</h3>
                    <p>Filas sin código ni serial, agrupadas por material y ubicación. Las cantidades solo se aplican al confirmar el lote.</p>
                    @foreach($quantityGroups as $group)
                        <div class="panol-group-proposal-row"><strong>{{ $group->cantidad }} {{ $group->cantidad === 1 ? 'unidad' : 'unidades' }} · {{ $group->material }}</strong><span>{{ $group->ubicacion }} · {{ $group->condiciones }}</span><small>Origen: {{ $group->origenes }}</small></div>
                    @endforeach
                </section>
            @endif
            @foreach($import->rows as $row)
                @php($review = $row->revision_json ?? [])
                @php($reasons = $review['reasons'] ?? [])
                @php($errors = $review['errors'] ?? [])
                <details class="panol-review-row" @if($row->resultado !== 'accepted')open @endif>
                    <summary><span>{{ $row->hoja }} · fila {{ $row->fila }} · {{ $row->datos_json['Categoria'] ?? 'Material' }} {{ $row->datos_json['Modelo'] ?? '' }}</span><span class="panol-pill {{ $row->resultado === 'blocked' ? 'is-blocked' : ($row->resultado !== 'accepted' ? 'is-warning' : '') }}">{{ $resultLabels[$row->resultado] ?? 'En revisión' }}</span></summary>
                    <div class="panol-review-body">
                        <dl class="panol-review-data">@foreach($row->datos_json as $field => $value)<div><dt>{{ $field }}</dt><dd>{{ $value !== '' ? $value : '—' }}</dd></div>@endforeach</dl>
                        @foreach(array_merge($errors, $reasons) as $issue)<div class="small mb-1 {{ in_array($issue, $errors, true) ? 'text-danger fw-semibold' : 'text-warning-emphasis' }}">{{ $labels[$issue] ?? 'Revisión requerida.' }}</div>@endforeach
                        @if($row->activos_candidatos_json)<div class="border rounded p-2 my-2"><strong class="small">Coincidencias institucionales para revisar</strong>@foreach($row->activos_candidatos_json as $assetId)@if($assets->has($assetId))@php($asset = $assets->get($assetId))<div class="small mt-2">Activo {{ $asset->activo_fijo ?: 'sin código' }} · {{ $asset->marca }} {{ $asset->modelo }} · serie {{ $asset->numero_serie ?: 'sin serie' }}</div>@endif @endforeach</div>@endif
                        @can('panol.confirmar', $panol)
                            <div class="panol-review-actions mt-3">
                                @if(in_array('numeric_identifier', $reasons, true))<form method="POST" action="{{ route('panoles.imports.resolve', [$panol, $import->uuid, $row->id]) }}">@csrf<input type="hidden" name="accion" value="confirm_numeric_identifier"><button class="btn btn-outline-primary" type="submit">Confirmar identificador</button></form>@endif
                                @if(in_array('serial_repeated_with_code', $reasons, true))<form method="POST" action="{{ route('panoles.imports.resolve', [$panol, $import->uuid, $row->id]) }}">@csrf<input type="hidden" name="accion" value="acknowledge_repeated_serial"><button class="btn btn-outline-primary" type="submit">Validar códigos distintos</button></form>@endif
                                @foreach(['institutional_match_review' => 'Validar coincidencia', 'ambiguous_asset_match' => 'Seleccionar coincidencia'] as $reason => $label)
                                    @if(in_array($reason, $reasons, true))
                                        @foreach($row->activos_candidatos_json ?? [] as $assetId)@if($assets->has($assetId))<form method="POST" action="{{ route('panoles.imports.resolve', [$panol, $import->uuid, $row->id]) }}">@csrf<input type="hidden" name="accion" value="link_asset"><input type="hidden" name="activo_id" value="{{ $assetId }}"><button class="btn btn-primary" type="submit">{{ $label }} · activo {{ $assetId }}</button></form>@endif @endforeach
                                        <form method="POST" action="{{ route('panoles.imports.resolve', [$panol, $import->uuid, $row->id]) }}">@csrf<input type="hidden" name="accion" value="not_same_asset"><button class="btn btn-outline-secondary" type="submit">No es el mismo activo</button></form>
                                    @endif
                                @endforeach
                                @if(in_array('existing_unit_change', $reasons, true))<form method="POST" action="{{ route('panoles.imports.resolve', [$panol, $import->uuid, $row->id]) }}">@csrf<input type="hidden" name="accion" value="approve_unit_update"><button class="btn btn-outline-warning" type="submit">Aprobar corrección de unidad</button></form>@endif
                                @if(in_array('existing_stock_change', $reasons, true))<form method="POST" action="{{ route('panoles.imports.resolve', [$panol, $import->uuid, $row->id]) }}">@csrf<input type="hidden" name="accion" value="preserve_existing_stock"><button class="btn btn-outline-warning" type="submit">Conservar saldo actual</button></form>@endif
                            </div>
                        @endcan
                    </div>
                </details>
            @endforeach
        </div>
        <aside class="panol-review-card panol-review-context" aria-label="Resumen de carga">
            <h2>Contexto del lote</h2><dl class="details-list"><dt>Estado</dt><dd>{{ $statusLabels[$import->estado] ?? 'En revisión' }}</dd><dt>Filas aceptadas</dt><dd>{{ $import->filas_aceptadas }}</dd><dt>En revisión</dt><dd>{{ $import->filas_revision }}</dd><dt>Bloqueadas</dt><dd>{{ $import->filas_bloqueadas }}</dd><dt>Creado por</dt><dd>{{ $import->creator?->name ?? '—' }}</dd></dl>
            @can('panol.confirmar', $panol)
                <form method="POST" action="{{ route('panoles.imports.confirm', [$panol, $import->uuid]) }}" class="mt-3">@csrf<button class="btn btn-primary w-100" type="submit" @disabled(! $isReady)>Confirmar carga</button><p class="panol-subtle mt-2">La confirmación vuelve a validar el archivo y el catálogo antes de guardar.</p></form>
            @endcan
        </aside>
    </div>
</section>
@endsection
