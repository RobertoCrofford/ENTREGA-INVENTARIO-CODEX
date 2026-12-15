@extends('layouts.app')

@section('title', 'Catálogo de Pañol · Inventario Institucional')

@section('content')
<section class="panol-page panol-catalog-page"
    data-catalog-page
    data-search-url="{{ route('panoles.catalog.search', $panol) }}"
    data-preview-url="{{ route('panoles.catalog.operations.preview', $panol) }}"
    data-export-url="{{ route('panoles.catalog.export', $panol) }}"
    data-can-manage="{{ auth()->user()->can('panol.gestionar_catalogo', $panol) ? 'true' : 'false' }}"
    data-can-export="{{ auth()->user()->can('panol.descargar', $panol) ? 'true' : 'false' }}">
    <nav class="panol-breadcrumb" aria-label="Ruta de navegación">
        <ol>
            <li><a href="{{ route('dashboard') }}">Inventario</a></li>
            <li><a href="{{ route('panoles.index') }}">Pañol</a></li>
            <li aria-current="page">Catálogo</li>
        </ol>
    </nav>

    <header class="panol-heading panol-catalog-heading">
        <div>
            <span class="panol-eyebrow">{{ $panol->nombre }}</span>
            <h1>Catálogo de Pañol</h1>
            <p>Consulta materiales y cantidades por ubicación física.</p>
        </div>
        <div class="panol-heading-actions">
            <div class="dropdown">
                <button class="btn btn-outline-primary dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Acciones del catálogo">
                    <i class="bi bi-three-dots" aria-hidden="true"></i>
                </button>
                <ul class="dropdown-menu dropdown-menu-end">
                    @can('panol.importar', $panol)
                        <li><a class="dropdown-item" href="{{ route('panoles.imports.index', $panol) }}"><i class="bi bi-cloud-arrow-up me-2" aria-hidden="true"></i>Carga inicial</a></li>
                    @endcan
                    @can('panol.descargar', $panol)
                        <li><a class="dropdown-item" href="{{ route('panoles.catalog.export', $panol) }}" data-catalog-export><i class="bi bi-file-earmark-spreadsheet me-2" aria-hidden="true"></i>Exportar catálogo</a></li>
                    @endcan
                </ul>
            </div>
        </div>
    </header>

    @include('panol._section-nav', ['panol' => $panol, 'contextCount' => $contextCount, 'activeSection' => 'catalog', 'catalogTotal' => $catalog->total()])

    <div class="panol-catalog-layout">
        <aside class="panol-catalog-filter-panel" id="catalog-filter-panel">
            <form method="GET" action="{{ route('panoles.catalog', $panol) }}" id="catalog-filter-form" class="panol-catalog-filters" role="search" aria-label="Filtrar catálogo" data-local-submit>
                <div class="panol-catalog-filter-title"><div><h2>Filtros</h2><small>Acota el catálogo del pañol</small></div><button class="btn btn-link" type="reset" data-filter-clear @if(!$locationId && !$state && !$term) hidden @endif>Limpiar</button></div>
                <div>
                    <label class="form-label" for="ubicacion">Ubicación</label>
                    <select id="ubicacion" class="form-select" name="ubicacion"><option value="">Todas las ubicaciones</option>@foreach($locations as $location)<option value="{{ $location->id }}" @selected((string) $locationId === (string) $location->id)>{{ $location->nombre }}</option>@endforeach</select>
                </div>
                <div>
                    <label class="form-label" for="estado">Estado</label>
                    <select id="estado" class="form-select" name="estado"><option value="">Todos los estados</option>@foreach($states as $option)<option value="{{ $option }}" @selected($state === $option)>{{ $option }}</option>@endforeach</select>
                </div>
                <button class="btn btn-primary panol-catalog-submit" type="submit">Aplicar filtros</button>
            </form>
        </aside>

        <main class="panol-catalog-main">
            @can('panol.gestionar_catalogo', $panol)
                <div class="panol-catalog-selection" data-selection-toolbar hidden>
                    <span><strong data-selection-count>0</strong> seleccionados</span>
                    <div><button class="btn btn-outline-primary" type="button" data-bulk-edit>Editar selección</button><button class="btn btn-outline-danger" type="button" data-bulk-retire>Dar de baja selección</button><button class="btn btn-link" type="button" data-selection-clear>Quitar selección</button></div>
                </div>
            @endcan
            <div class="panol-card panol-catalog-card">
                <div class="panol-card-header">
                    <div><h2>Materiales del pañol</h2><small data-catalog-result-summary>{{ number_format($catalog->total(), 0, ',', '.') }} resultados · {{ $locationId ? 'ubicación filtrada' : 'todas las ubicaciones' }}</small></div>
                </div>
                <div class="panol-catalog-search-row">
                    <div class="panol-catalog-search">
                        <label class="visually-hidden" for="buscar-material">Buscar material</label>
                        <input id="buscar-material" class="form-control" type="search" name="q" value="{{ $term }}" form="catalog-filter-form" placeholder="Buscar nombre, modelo, código o serial" autocomplete="off" aria-describedby="catalog-search-help">
                        <span class="visually-hidden" id="catalog-search-help">La búsqueda se actualiza mientras escribes. Los códigos conservan sus ceros iniciales.</span>
                    </div>
                    <button class="btn btn-outline-primary panol-mobile-filter-toggle" type="button" data-filter-toggle aria-expanded="false" aria-controls="catalog-filter-panel">
                        <i class="bi bi-sliders" aria-hidden="true"></i><span>Filtros</span><span class="badge rounded-pill text-bg-primary" data-active-filter-count hidden></span>
                    </button>
                </div>
                <div class="panol-catalog-feedback" role="status" aria-live="polite" data-catalog-feedback hidden></div>
                <div class="panol-table-wrap" tabindex="0" aria-label="Tabla de materiales, desplazamiento horizontal disponible" data-catalog-table-wrap @if(! $catalog->count()) hidden @endif>
                        <table class="table panol-table panol-catalog-table">
                            <colgroup>
                                @can('panol.gestionar_catalogo', $panol)<col class="panol-col-select">@endcan
                                <col class="panol-col-material"><col class="panol-col-location"><col class="panol-col-state"><col class="panol-col-quantity"><col class="panol-col-code"><col class="panol-col-actions">
                            </colgroup>
                            <thead><tr>
                                @can('panol.gestionar_catalogo', $panol)<th scope="col" class="panol-select-col"><input class="form-check-input" type="checkbox" aria-label="Seleccionar todas las filas de esta página" data-select-all></th>@endcan
                                <th scope="col">Material</th><th scope="col">Ubicación</th><th scope="col">Estado</th><th scope="col">Cantidad</th><th scope="col" class="panol-code-col">Código</th><th scope="col">Acciones</th>
                            </tr></thead>
                            <tbody data-catalog-rows>
                                @foreach($catalog as $row)
                                    <tr data-catalog-row data-target-type="{{ $row->target_type }}" data-target-id="{{ $row->target_id }}">
                                        @can('panol.gestionar_catalogo', $panol)<td class="panol-select-col"><input class="form-check-input" type="checkbox" aria-label="Seleccionar {{ $row->material }} en {{ $row->ubicacion }}" data-row-select></td>@endcan
                                        @php($description = collect([$row->marca, $row->modelo, $row->tipo])->filter()->unique()->implode(' · '))
                                        <td class="panol-catalog-material-col"><strong class="panol-material-name">{{ $row->material }}</strong><span class="panol-subtle">{{ $description }}@if($row->custodia_pendiente) · Custodia pendiente @endif</span></td>
                                        <td class="panol-location-col">{{ $row->ubicacion }}</td>
                                        <td class="panol-state-col"><span class="panol-status">{{ $row->estado }}</span></td>
                                        <td class="panol-quantity-col"><strong>{{ number_format($row->cantidad, 0, ',', '.') }}</strong> <span class="panol-quantity-label">{{ $row->cantidad === 1 ? 'unidad' : 'unidades' }}</span></td>
                                        <td class="panol-code-col">{{ $row->codigo ?: '—' }}</td>
                                        <td class="panol-catalog-row-actions">
                                            <div class="panol-catalog-actions">
                                            <button class="btn btn-outline-primary panol-row-detail" type="button" data-row-detail
                                                data-material="{{ $row->material }}" data-description="{{ $row->detalle_material }}" data-type="{{ $row->tipo }}" data-location="{{ $row->ubicacion }}" data-location-id="{{ $row->ubicacion_id }}" data-status="{{ $row->estado }}" data-status-detail="{{ $row->estado_detalle }}" data-quantity="{{ $row->cantidad }}" data-available="{{ $row->cantidad_disponible }}" data-code="{{ $row->codigo }}" data-serial="{{ $row->serial }}" data-custody="{{ $row->custodia_pendiente ? '1' : '0' }}" data-comment="{{ $row->detalle }}" data-category="{{ $row->categoria }}" data-brand="{{ $row->marca }}" data-model="{{ $row->modelo }}" aria-label="Ver detalle de {{ $row->material }}">Ver detalle</button>
                                            @can('panol.gestionar_catalogo', $panol)
                                                <div class="dropdown panol-row-menu">
                                                    <button class="btn btn-outline-primary" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Acciones para {{ $row->material }}"><i class="bi bi-three-dots-vertical" aria-hidden="true"></i></button>
                                                    <ul class="dropdown-menu dropdown-menu-end">
                                                        <li><button class="dropdown-item" type="button" data-row-edit>Editar</button></li>
                                                        <li><button class="dropdown-item" type="button" data-row-rename>Renombrar ficha compartida</button></li>
                                                        @if($row->target_type === 'saldo')
                                                            <li><button class="dropdown-item" type="button" data-row-adjust>Ajustar cantidad</button></li>
                                                        @endif
                                                        <li><button class="dropdown-item text-danger" type="button" data-row-retire>Dar de baja</button></li>
                                                    </ul>
                                                </div>
                                            @endcan
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                <div class="panol-empty" data-catalog-empty @if($catalog->count()) hidden @endif><i class="bi bi-search fs-2 d-block mb-2" aria-hidden="true"></i>No encontramos materiales con esos filtros.</div>
                <nav class="panol-catalog-pagination" aria-label="Páginas del catálogo" data-catalog-pagination @if(! $catalog->hasPages()) hidden @endif>{{ $catalog->links() }}</nav>
            </div>
        </main>
    </div>

    <div class="modal fade panol-catalog-modal" id="catalog-detail-modal" tabindex="-1" aria-labelledby="catalog-detail-title" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
            <div class="modal-header"><div><span class="panol-eyebrow">Ficha del catálogo</span><h2 class="modal-title" id="catalog-detail-title" data-detail-title>Detalle del material</h2></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar detalle"></button></div>
            <div class="modal-body"><p class="panol-catalog-detail-subtitle" data-detail-description></p><dl class="panol-catalog-detail-grid" data-detail-fields></dl></div>
            <div class="modal-footer"><button class="btn btn-outline-primary" type="button" data-bs-dismiss="modal">Cerrar</button></div>
        </div></div>
    </div>

    @can('panol.gestionar_catalogo', $panol)
    <div class="modal fade panol-catalog-modal panol-operation-modal" id="catalog-operation-modal" tabindex="-1" aria-labelledby="catalog-operation-title" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
                <form data-local-submit data-operation-form>
                    <div class="modal-header"><div><span class="panol-eyebrow">Gestión de catálogo</span><h2 class="modal-title" id="catalog-operation-title" data-operation-title>Editar material</h2></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar edición"></button></div>
                    <div class="modal-body">
                        <p class="panol-operation-description" data-operation-description></p>
                        <div class="panol-operation-fields" data-operation-fields></div>
                        <div class="mb-3" data-operation-reason-field><label class="form-label" for="catalog-operation-reason">Motivo</label><textarea id="catalog-operation-reason" class="form-control" rows="2" maxlength="1000" required data-operation-reason></textarea></div>
                        <div class="panol-operation-scope" data-operation-scope hidden></div>
                        <div class="alert alert-danger" role="alert" data-operation-error hidden></div>
                        <div class="alert alert-success" role="status" aria-live="polite" data-operation-success hidden></div>
                    </div>
                    <div class="modal-footer"><button class="btn btn-outline-secondary" type="button" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary" type="submit" data-operation-preview>Previsualizar cambios</button><button class="btn btn-primary" type="button" data-operation-confirm hidden>Confirmar cambios</button></div>
                </form>
            </div></div>
        </div>
    @endcan
</section>
@endsection

@push('scripts')
    @vite('resources/js/panol-catalog.js')
@endpush
