<div class="panol-toolbar panol-section-toolbar @if(($activeSection ?? '') === 'catalog') panol-catalog-toolbar @endif">
    <nav class="panol-tabs" aria-label="Secciones de Pañol">
        @can('panol.operar_prestamos', $panol)
            <a href="{{ route('panoles.circulation.index', $panol) }}" @if(($activeSection ?? '') === 'circulation') aria-current="page" @endif>Mostrador</a>
        @endcan
        @can('panol.consultar', $panol)
            <a href="{{ route('panoles.catalog', $panol) }}" @if(($activeSection ?? '') === 'catalog') aria-current="page" @endif>Catálogo</a>
        @endcan
        @can('panol.operar_prestamos', $panol)
            <a href="{{ route('panoles.students.index', $panol) }}" @if(($activeSection ?? '') === 'students') aria-current="page" @endif>Alumnos</a>
        @endcan
    </nav>
    @if(($contextCount ?? 1) > 1)
        <a class="btn btn-link panol-context-switch" href="{{ route('panoles.index', ['selector' => 1]) }}">Cambiar pañol</a>
    @endif
    @if(($catalogTotal ?? 0) > 0)
        <span class="panol-catalog-total">{{ number_format($catalogTotal, 0, ',', '.') }} registros</span>
    @endif
</div>
