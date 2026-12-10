@extends('layouts.app')

@section('title', 'Catálogo de Pañol · Inventario Institucional')

@section('content')
<section class="panol-page">
    <nav class="panol-breadcrumb" aria-label="Ruta de navegación">
        <ol>
            <li><a href="{{ route('dashboard') }}">Inventario</a></li>
            <li><a href="{{ route('panoles.index') }}">Pañol</a></li>
            <li aria-current="page">Catálogo</li>
        </ol>
    </nav>
    <div class="panol-heading">
        <div><span class="panol-eyebrow">{{ $panol->nombre }}</span><h1>Catálogo de Pañol</h1><p>Consulta materiales y cantidades por ubicación física.</p></div>
        @can('panol.importar', $panol)<a class="btn btn-primary" href="{{ route('panoles.imports.index', $panol) }}"><i class="bi bi-upload me-1" aria-hidden="true"></i>Cargar Excel</a>@endcan
    </div>

    <div class="panol-toolbar"><nav class="panol-tabs" aria-label="Secciones de Pañol"><a href="{{ route('panoles.catalog', $panol) }}" aria-current="page">Catálogo</a><a href="{{ route('panoles.imports.index', $panol) }}">Carga inicial</a></nav></div>

    <form method="GET" action="{{ route('panoles.catalog', $panol) }}" class="panol-filters" role="search" aria-label="Filtrar catálogo">
        <div><label class="form-label" for="buscar-material">Buscar material</label><input id="buscar-material" class="form-control" type="search" name="q" value="{{ $term }}" placeholder="Nombre, código, marca o modelo"></div>
        <div><label class="form-label" for="ubicacion">Ubicación</label><select id="ubicacion" class="form-select" name="ubicacion"><option value="">Todas las ubicaciones</option>@foreach($locations as $location)<option value="{{ $location->id }}" @selected((string) $locationId === (string) $location->id)>{{ $location->nombre }}</option>@endforeach</select></div>
        <div><label class="form-label" for="estado">Estado</label><select id="estado" class="form-select" name="estado"><option value="">Todos los estados</option>@foreach($states as $option)<option value="{{ $option }}" @selected($state === $option)>{{ $option }}</option>@endforeach</select></div>
        <button class="btn btn-outline-primary" type="submit"><i class="bi bi-funnel me-1" aria-hidden="true"></i>Filtrar</button>
        <a class="btn btn-outline-secondary d-inline-flex align-items-center" href="{{ route('panoles.catalog', $panol) }}">Limpiar</a>
    </form>

    <div class="panol-card">
        <div class="panol-card-header"><div><h2>Materiales del pañol</h2><p>{{ $catalog->total() }} resultados · {{ $locationId ? 'ubicación filtrada' : 'todas las ubicaciones' }}</p></div><span class="small text-body-secondary">Cantidades por ubicación</span></div>
        @if($catalog->count())
            <div class="panol-table-wrap" tabindex="0" aria-label="Tabla de materiales, desplazamiento horizontal disponible">
                <table class="table panol-table"><colgroup><col class="panol-col-material"><col class="panol-col-location"><col class="panol-col-state"><col class="panol-col-quantity"><col class="panol-col-code"><col class="panol-col-details"></colgroup><thead><tr><th scope="col">Material</th><th scope="col">Ubicación</th><th scope="col">Estado</th><th scope="col">Cantidad</th><th scope="col">Código instituto</th><th scope="col"><span class="visually-hidden">Detalle</span></th></tr></thead>
                    <tbody>@foreach($catalog as $row)
                        <tr>
                            <td>
                                <span class="panol-material-name">{{ $row->material }}</span>
                                <span class="panol-subtle">{{ $row->detalle_material }}@if($row->custodia_pendiente)
                                    · Custodia por resolver
                                @endif</span>
                            </td>
                            <td>{{ $row->ubicacion }}</td><td><span class="panol-status">{{ $row->estado }}</span></td>
                            <td class="fw-semibold">{{ $row->cantidad }} {{ $row->cantidad === 1 ? 'unidad' : 'unidades' }}</td>
                            <td>{{ $row->codigo ?: '—' }}</td>
                            <td>
                                <details class="panol-catalog-details">
                                    <summary aria-label="Ver detalle de {{ $row->material }}">Ver detalle</summary>
                                    <dl>
                                        <div><dt>Tipo</dt><dd>{{ $row->tipo }}</dd></div>
                                        @if($row->cantidad_estados > 1)<div><dt>Distribución de estados</dt><dd>{{ $row->estado_detalle }}</dd></div>@endif
                                        <div><dt>Serial</dt><dd>{{ $row->serial ?: '—' }}</dd></div>
                                        <div><dt>Disponibilidad</dt><dd><span class="panol-pill {{ $row->disponibilidad === 'no_disponible' ? 'is-warning' : '' }}">{{ $row->disponibilidad === 'no_disponible' ? 'No disponible' : 'Disponible' }}</span></dd></div>
                                    </dl>
                                </details>
                            </td>
                        </tr>
                    @endforeach</tbody>
                </table>
            </div>
            {{ $catalog->links() }}
        @else
            <div class="panol-empty"><i class="bi bi-search fs-2 d-block mb-2" aria-hidden="true"></i>No encontramos materiales con esos filtros.</div>
        @endif
    </div>
</section>
@endsection
