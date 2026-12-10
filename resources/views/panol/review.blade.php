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
    $isReady = $import->estado === 'ready';
    $sheetNames = $import->rows->pluck('hoja')->unique()->join(', ');
    $panolContextName = preg_replace('/^Pañol de\s+/u', '', $panol->nombre) ?: $panol->nombre;
    $grouped = $import->rows->filter(fn ($row) => $row->clave_grupo !== null)->groupBy('clave_grupo');
    $displayRows = collect();

    foreach ($import->rows as $row) {
        if ($row->clave_grupo !== null) {
            if ($grouped->get($row->clave_grupo)->first()->id !== $row->id) continue;
            $members = $grouped->get($row->clave_grupo);
            $displayRows->push((object) ['row' => $row, 'members' => $members, 'number' => $members->count() > 1 ? $members->first()->fila.'–'.$members->last()->fila : (string) $row->fila]);
        } else {
            $displayRows->push((object) ['row' => $row, 'members' => collect([$row]), 'number' => (string) $row->fila]);
        }
    }

    $reviewRows = $displayRows->map(function ($item) use ($assets, $labels) {
        $row = $item->row;
        $review = $row->revision_json ?? [];
        $errors = $review['errors'] ?? [];
        $reasons = $review['reasons'] ?? [];
        $kind = match (true) {
            $row->resultado === 'blocked' => 'Bloqueante',
            $row->resultado === 'match_pending' || in_array('institutional_match_review', $reasons, true) || in_array('ambiguous_asset_match', $reasons, true) => 'Coincidencia',
            $row->resultado === 'accepted' => 'Aceptada',
            default => 'En revisión',
        };
        $data = $row->datos_json ?? [];
        $material = trim((string) ($data['Categoria'] ?? ''));
        $item->kind = $kind;
        $item->material = $material ?: 'Material sin clasificar';
        $item->location = $data['Bodega'] ?? 'Sin ubicación';
        $item->quantity = $item->members->count();
        $item->errors = $errors;
        $item->reasons = $reasons;
        $item->issues = array_values(array_unique(array_merge($errors, $reasons)));
        $item->isQuantity = $row->clave_grupo !== null;
        $sourceLines = $item->members->pluck('fila')->values();
        $sourceRows = $sourceLines->count() > 1
            ? $sourceLines->slice(0, -1)->join(', ').' y '.$sourceLines->last()
            : (string) $sourceLines->first();
        $shortLabels = [
            'missing_location' => 'Falta la ubicación física; complétala en el archivo.',
            'missing_material' => 'Modelo ausente: completa el modelo en el archivo.',
            'institutional_match_review' => 'Posible activo institucional: decisión manual pendiente antes de registrar disponibilidad.',
            'ambiguous_asset_match' => 'Hay varias coincidencias posibles; selecciona una o indica que no es el mismo activo.',
            'existing_unit_change' => 'Los datos difieren de una unidad registrada; revisa antes de aplicar.',
            'existing_stock_change' => 'El saldo actual difiere del archivo; resuelve antes de confirmar.',
            'numeric_identifier' => 'Confirma que el identificador conserva su valor original.',
        ];
        $item->summary = $item->isQuantity
            ? $item->quantity.' '.($item->quantity === 1 ? 'unidad' : 'unidades').' sin código ni serial · fila'.($item->quantity === 1 ? ' ' : 's ').$sourceRows.'.'
            : ($kind === 'Aceptada'
                ? ((string) ($data['Codigo Instituto'] ?? '') !== '' ? '1 unidad identificada · código '.$data['Codigo Instituto'].'.' : ((string) ($data['Serial'] ?? '') !== '' ? '1 unidad identificada · serie '.$data['Serial'].'.' : ((string) ($data['Modelo'] ?? '') !== '' ? 'Modelo '.$data['Modelo'].' · fila '.$item->number.'.' : '1 unidad revisada.')))
                : collect($item->issues)->map(fn ($issue) => $shortLabels[$issue] ?? ($labels[$issue] ?? 'Revisión requerida.'))->unique()->join(' '));
        $item->resolvedAsset = $row->activo_resuelto_id ? $assets->get($row->activo_resuelto_id) : null;
        if ($item->resolvedAsset) {
            $item->summary = 'Decisión registrada: vincular '.$item->resolvedAsset->activo_fijo.'; no duplicar disponibilidad.';
        }
        return $item;
    });
    $acceptedCount = $reviewRows->where('kind', 'Aceptada')->count();
    $blockedCount = $reviewRows->where('kind', 'Bloqueante')->count();
    $matchCount = $reviewRows->where('kind', 'Coincidencia')->count();
    $reviewCount = $reviewRows->where('kind', 'En revisión')->count();
    $pendingCount = $blockedCount + $matchCount + $reviewCount;
    $pendingRowsCount = $matchCount + $reviewCount;
    $pendingFilterLabel = $reviewCount > 0 ? 'Pendientes de revisión' : 'Coincidencias';
    $pendingFilterValue = $reviewCount > 0 ? 'Pendientes' : 'Coincidencias';
    $pendingActions = [
        'missing_location' => 'completa la ubicación física',
        'missing_material' => 'corrige el modelo ausente',
        'formula_identifier' => 'revisa el identificador obtenido de una fórmula',
        'formula_data' => 'revisa el campo que contiene una fórmula',
        'precision_doubt' => 'confirma el identificador numérico',
        'numeric_identifier' => 'confirma que el identificador conserva su valor original',
        'duplicate_institution_code' => 'corrige el código institucional repetido',
        'duplicate_catalog_code' => 'resuelve el código institucional duplicado',
        'serial_repeated_with_code' => 'valida que los códigos identifiquen unidades distintas',
        'serial_collision_without_code' => 'corrige el serial repetido y asigna un identificador',
        'ambiguous_asset_match' => 'resuelve la coincidencia ambigua',
        'institutional_match_review' => 'resuelve la coincidencia',
        'asset_link_collision' => 'resuelve la coincidencia ya vinculada',
        'existing_unit_change' => 'revisa los cambios de unidad',
        'existing_stock_change' => 'resuelve el cambio de saldo',
        'field_too_long' => 'acorta el campo que excede el límite',
    ];
    $pendingMessages = $reviewRows->whereIn('kind', ['Bloqueante', 'Coincidencia', 'En revisión'])->flatMap(fn ($item) => $item->issues)->unique()->map(fn ($issue) => $pendingActions[$issue] ?? 'Revisa las incidencias indicadas')->values();
    $pendingSummary = $pendingMessages->isNotEmpty()
        ? ucfirst($pendingMessages->shift()).($pendingMessages->isNotEmpty() ? ' y '.$pendingMessages->join(' y ') : '')
        : 'Revisa las filas marcadas';
    $resolvedRows = $reviewRows->filter(fn ($item) => $item->resolvedAsset !== null);
    $hasFlashUpload = session()->has('success') || session()->has('warning');
@endphp
<section class="panol-page panol-review-page">
    <nav class="panol-breadcrumb" aria-label="Ruta de navegación"><ol><li><a href="{{ route('dashboard') }}">Inventario</a></li><li><a href="{{ route('panoles.index') }}">Pañol</a></li><li aria-current="page">Carga inicial</li></ol></nav>
    @if($hasFlashUpload)<div class="alert alert-success panol-review-upload-flash" role="status">Archivo cargado para revisión. La vista previa no modifica existencias.</div>@endif
    <div class="panol-heading panol-review-heading"><div><span class="panol-eyebrow">{{ $panol->nombre }}</span><h1>Revisar carga inicial</h1><p>Revisa cada fila antes de aplicar saldos al pañol.</p></div><a class="btn btn-primary" href="{{ route('panoles.catalog', $panol) }}"><span aria-hidden="true">←</span> Volver al catálogo</a></div>
    <div class="panol-toolbar"><nav class="panol-tabs" aria-label="Secciones de Pañol"><a href="{{ route('panoles.catalog', $panol) }}">Catálogo</a><a href="{{ route('panoles.imports.index', $panol) }}" aria-current="page">Carga inicial</a></nav></div>
    @if($import->estado === 'confirmed')
        <div class="alert alert-success panol-review-alert" role="status">
            <strong>Carga confirmada</strong><br>
            {{ $import->filas_aceptadas }} filas aceptadas; se aplicaron las cantidades aprobadas.
            @if($import->confirmado_at)
                Confirmada el {{ $import->confirmado_at->timezone('America/Santiago')->format('d-m-Y H:i') }}
                @if($import->confirmer)
                    por {{ $import->confirmer->name }}
                @endif
                .
            @endif
        </div>
    @else
        <div class="alert alert-warning panol-review-alert" role="status" aria-live="polite"><strong>{{ $isReady ? 'Lista para confirmar' : ($pendingCount > 0 ? 'Hay '.$pendingCount.' filas que requieren revisión' : 'El lote requiere revisión') }}</strong><br>{{ $isReady ? 'Se resolvieron las incidencias. Al confirmar se debe revalidar el catálogo.' : $pendingSummary.' antes de confirmar. La vista previa no modifica saldos.' }}</div>
    @endif
    @error('revision')<div class="alert alert-danger" role="alert">{{ $message }}</div>@enderror
    <div class="panol-review-summary" aria-label="Resumen de filas">
        <div class="panol-review-metric"><span>Registros revisados</span><strong>{{ $reviewRows->count() }}</strong></div>
        <div class="panol-review-metric"><span>Aceptadas</span><strong>{{ $acceptedCount }}</strong></div>
        <div class="panol-review-metric"><span>Bloqueantes</span><strong>{{ $blockedCount }}</strong></div>
        <div class="panol-review-metric"><span>{{ $reviewCount > 0 ? 'Pendientes de revisión' : 'Coincidencias pendientes' }}</span><strong>{{ $pendingRowsCount }}</strong></div>
    </div>
    <div class="panol-review-grid">
        <section class="panol-review-table panol-card" aria-labelledby="panol-review-table-title">
            <header class="panol-review-table-head"><h2 id="panol-review-table-title">Detalle por fila</h2><small>{{ $import->rows->pluck('hoja')->unique()->count() === 1 ? 'Hoja' : 'Hojas' }} {{ $sheetNames }} · conserva el origen de cada registro</small></header>
            <div class="panol-review-filterbar" role="group" aria-label="Filtrar filas por resultado">
                @foreach([['Todas', 'Todas', $reviewRows->count()], ['Aceptadas', 'Aceptadas', $acceptedCount], ['Bloqueantes', 'Bloqueantes', $blockedCount], [$pendingFilterValue, $pendingFilterLabel, $pendingRowsCount]] as [$filterValue, $filterLabel, $filterCount])
                    <button class="btn {{ $loop->first ? 'btn-primary' : 'btn-outline-primary' }}" type="button" data-review-filter="{{ $filterValue }}" aria-pressed="{{ $loop->first ? 'true' : 'false' }}">{{ $filterLabel }} · {{ $filterCount }}</button>
                @endforeach
            </div>
            <div class="panol-review-table-wrap" tabindex="0" aria-label="Tabla de revisión, desplazamiento horizontal disponible">
                <table class="table align-middle mb-0 panol-review-data-table {{ $isReady ? 'is-ready' : '' }}"><colgroup><col><col><col><col></colgroup><thead><tr><th scope="col">Fila</th><th scope="col">Material / ubicación</th><th scope="col">Resultado</th><th scope="col">Detalle y acción</th></tr></thead><tbody>
                    @foreach($reviewRows as $item)
                        @php($row = $item->row)
                        <tr data-review-result="{{ $item->kind }}">
                            <td>@if($item->kind === 'Aceptada')<button class="btn btn-link panol-review-row-detail panol-review-row-origin" type="button" data-review-toggle="review-detail-{{ $row->id }}" aria-label="Ver origen de fila {{ $item->number }}" aria-expanded="false" aria-controls="review-detail-{{ $row->id }}">{{ $item->number }}</button>@else{{ $item->number }}@endif</td>
                            <td><strong>{{ $item->material }}</strong><span class="panol-review-location">{{ $item->location }}</span></td>
                            <td><span class="panol-review-tag {{ $item->kind === 'Bloqueante' ? 'is-blocked' : ($item->kind === 'Coincidencia' ? 'is-warning' : '') }}">{{ $item->kind }}</span></td>
                            <td><span>{{ $item->summary }}</span>@if($item->kind !== 'Aceptada')<button class="btn btn-outline-primary panol-review-row-action" type="button" data-review-toggle="review-detail-{{ $row->id }}" aria-expanded="false" aria-controls="review-detail-{{ $row->id }}">Revisar fila {{ $item->number }}</button>@endif</td>
                        </tr>
                        <tr class="panol-review-expanded" id="review-detail-{{ $row->id }}" hidden><td colspan="4"><div class="panol-review-expanded-content">
                            <div class="panol-review-expanded-title"><strong>Detalle de {{ $row->hoja }} · fila{{ $item->members->count() > 1 ? 's' : '' }} {{ $item->members->pluck('fila')->join(', ') }}</strong><button class="btn-close" type="button" data-review-close aria-label="Cerrar detalle"></button></div>
                            @if($item->members->count() > 1)<p class="panol-review-origin"><strong>{{ $item->quantity }} unidades agrupadas.</strong> Origen: {{ $item->members->map(fn ($source) => $source->hoja.' · fila '.$source->fila)->join(', ') }}.</p>@endif
                            <dl class="panol-review-fields">@foreach($row->datos_json as $field => $value)<div><dt>{{ $field }}</dt><dd>{{ $value !== '' ? $value : '—' }}</dd></div>@endforeach</dl>
                            @foreach($item->issues as $issue)<p class="panol-review-issue {{ in_array($issue, $item->errors, true) ? 'is-error' : 'is-warning' }}">{{ $labels[$issue] ?? 'Revisión requerida.' }}</p>@endforeach
                            @if($row->activos_candidatos_json)<div class="panol-review-candidates"><strong>Coincidencias institucionales para revisar</strong>@foreach($row->activos_candidatos_json as $assetId)@if($assets->has($assetId))@php($asset = $assets->get($assetId))<p>Activo {{ $asset->activo_fijo ?: 'sin código' }} · {{ $asset->marca }} {{ $asset->modelo }} · serie {{ $asset->numero_serie ?: 'sin serie' }}</p>@endif @endforeach</div>@endif
                            @if($import->estado !== 'confirmed')
                            @can('panol.confirmar', $panol)
                                <div class="panol-review-actions">
                                    @if(in_array('numeric_identifier', $item->reasons, true))<form method="POST" action="{{ route('panoles.imports.resolve', [$panol, $import->uuid, $row->id]) }}">@csrf<input type="hidden" name="accion" value="confirm_numeric_identifier"><button class="btn btn-outline-primary" type="submit">Confirmar identificador</button></form>@endif
                                    @if(in_array('serial_repeated_with_code', $item->reasons, true))<form method="POST" action="{{ route('panoles.imports.resolve', [$panol, $import->uuid, $row->id]) }}">@csrf<input type="hidden" name="accion" value="acknowledge_repeated_serial"><button class="btn btn-outline-primary" type="submit">Validar códigos distintos</button></form>@endif
                                    @foreach(['institutional_match_review' => 'Validar coincidencia', 'ambiguous_asset_match' => 'Seleccionar coincidencia'] as $reason => $label)
                                        @if(in_array($reason, $item->reasons, true))
                                            @foreach($row->activos_candidatos_json ?? [] as $assetId)@if($assets->has($assetId))<form method="POST" action="{{ route('panoles.imports.resolve', [$panol, $import->uuid, $row->id]) }}">@csrf<input type="hidden" name="accion" value="link_asset"><input type="hidden" name="activo_id" value="{{ $assetId }}"><button class="btn btn-primary" type="submit">{{ $label }} · activo {{ $assetId }}</button></form>@endif @endforeach
                                            <form method="POST" action="{{ route('panoles.imports.resolve', [$panol, $import->uuid, $row->id]) }}">@csrf<input type="hidden" name="accion" value="not_same_asset"><button class="btn btn-outline-secondary" type="submit">No es el mismo activo</button></form>
                                        @endif
                                    @endforeach
                                    @if(in_array('existing_unit_change', $item->reasons, true))<form method="POST" action="{{ route('panoles.imports.resolve', [$panol, $import->uuid, $row->id]) }}">@csrf<input type="hidden" name="accion" value="approve_unit_update"><button class="btn btn-outline-warning" type="submit">Aprobar corrección de unidad</button></form>@endif
                                    @if(in_array('existing_stock_change', $item->reasons, true))<form method="POST" action="{{ route('panoles.imports.resolve', [$panol, $import->uuid, $row->id]) }}">@csrf<input type="hidden" name="accion" value="preserve_existing_stock"><button class="btn btn-outline-warning" type="submit">Conservar saldo actual</button></form>@endif
                                </div>
                            @endcan
                            @endif
                        </div></td></tr>
                    @endforeach
                </tbody></table>
            </div>
            <footer class="panol-review-footer">
                <small>{{ $import->estado === 'confirmed' ? 'Resultado confirmado y persistido.' : ($isReady ? 'Lista. Se requiere revalidación en servidor.' : 'Confirmación no disponible: quedan '.$pendingCount.' filas por revisar.') }}</small>
                @if($import->estado !== 'confirmed')
                    @can('panol.confirmar', $panol)<form method="POST" action="{{ route('panoles.imports.confirm', [$panol, $import->uuid]) }}">@csrf<button class="btn btn-primary" type="submit" @disabled(! $isReady)>Confirmar carga inicial</button></form>@endcan
                @endif
            </footer>
        </section>
        <aside class="panol-review-context panol-card" aria-label="Contexto del archivo">
            <h2>Archivo de carga</h2>
            <p>
                @can('panol.descargar', $panol)
                    <a class="panol-review-download" href="{{ route('panoles.imports.original', [$panol, $import->uuid]) }}" aria-label="Descargar original {{ $import->archivo_nombre }}">
                        <strong>{{ $import->archivo_nombre }}</strong><br>
                        <span class="panol-review-file-data">{{ $import->rows->pluck('hoja')->unique()->count() === 1 ? 'Hoja' : 'Hojas' }}: {{ $sheetNames ?: '—' }}<br>Pañol: {{ $panolContextName }}</span>
                    </a>
                @else
                    <strong>{{ $import->archivo_nombre }}</strong><br>{{ $import->rows->pluck('hoja')->unique()->count() === 1 ? 'Hoja' : 'Hojas' }}: {{ $sheetNames ?: '—' }}<br>Pañol: {{ $panolContextName }}
                @endcan
            </p>
            <hr>
            <h3>Antes de confirmar</h3><p>Se conservarán las ubicaciones, identificadores como texto y filas de origen. La confirmación revalida el catálogo.</p>
            @forelse($reviewRows->whereIn('kind', ['Coincidencia', 'En revisión']) as $item)
                <p><strong>{{ $item->kind === 'Coincidencia' ? 'Decisión' : 'Revisión' }} · fila {{ $item->number }}</strong><br>{{ $item->kind === 'Coincidencia' ? 'Pendiente de revisión manual.' : $item->summary }}</p>
            @empty
                @foreach($resolvedRows as $item)
                    <p><strong>Decisión{{ $import->rows->pluck('hoja')->unique()->count() > 1 ? ' · '.$item->row->hoja : '' }} · fila {{ $item->number }}</strong><br><span class="d-none d-sm-inline">Vincular activo institucional; no duplicar disponibilidad.</span><span class="d-sm-none">Vincular {{ $item->resolvedAsset->activo_fijo }}.<br>Custodia pendiente.</span></p>
                @endforeach
            @endforelse
            <small>{{ $import->estado === 'confirmed' ? 'Archivo de la carga confirmada' : 'Archivo en revisión' }}</small>
        </aside>
    </div>
</section>
@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', () => {
    const filters = [...document.querySelectorAll('[data-review-filter]')];
    filters.forEach(button => button.addEventListener('click', () => {
        filters.forEach(item => { item.classList.replace('btn-primary', 'btn-outline-primary'); item.setAttribute('aria-pressed', 'false'); });
        button.classList.replace('btn-outline-primary', 'btn-primary'); button.setAttribute('aria-pressed', 'true');
        document.querySelectorAll('[data-review-result]').forEach(row => {
            const matches = button.dataset.reviewFilter === 'Pendientes'
                ? ['Coincidencia', 'En revisión'].includes(row.dataset.reviewResult)
                : row.dataset.reviewResult === button.dataset.reviewFilter;
            const hidden = button.dataset.reviewFilter !== 'Todas' && !matches;
            row.hidden = hidden;
            const trigger = row.querySelector('[data-review-toggle]');
            const detail = trigger ? document.getElementById(trigger.dataset.reviewToggle) : null;
            if (hidden && detail) detail.hidden = true;
            if (hidden && trigger) trigger.setAttribute('aria-expanded', 'false');
        });
    }));
    document.querySelectorAll('[data-review-toggle]').forEach(button => button.addEventListener('click', () => {
        const detail = document.getElementById(button.dataset.reviewToggle);
        const expanded = button.getAttribute('aria-expanded') === 'true';
        button.setAttribute('aria-expanded', String(!expanded));
        detail.hidden = expanded;
        if (!expanded) detail.querySelector('[data-review-close]')?.focus();
    }));
    document.querySelectorAll('[data-review-close]').forEach(button => button.addEventListener('click', () => {
        const detail = button.closest('.panol-review-expanded');
        const trigger = document.querySelector(`[data-review-toggle="${detail.id}"]`);
        detail.hidden = true;
        trigger?.setAttribute('aria-expanded', 'false');
        trigger?.focus();
    }));
});
</script>
@endpush
@endsection
