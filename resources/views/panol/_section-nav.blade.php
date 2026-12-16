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
        <a class="btn btn-link panol-context-switch" href="{{ route('panoles.index', ['selector' => 1]) }}" data-bs-toggle="modal" data-bs-target="#panol-context-modal">Cambiar pañol</a>
    @endif
    @if(($catalogTotal ?? 0) > 0)
        <span class="panol-catalog-total">{{ number_format($catalogTotal, 0, ',', '.') }} registros</span>
    @endif
</div>

@if(($contextCount ?? 1) > 1)
    @php($availableContexts = app(\App\Services\Panol\PanolContextService::class)->membershipsFor(auth()->user()))
    <div class="modal fade panol-context-modal {{ ($activeSection ?? '') === 'students' ? 'panol-students-context-modal' : '' }}" id="panol-context-modal" data-panol-context-modal tabindex="-1" aria-labelledby="panol-context-title" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
            <form method="POST" action="{{ route('panoles.context.select') }}">
                @csrf
                <div class="modal-header"><h2 class="modal-title" id="panol-context-title">Cambiar pañol</h2>
                    @if(($activeSection ?? '') === 'students')
                        <button class="panol-students-context-close" type="button" data-bs-dismiss="modal" aria-label="Cerrar">×</button>
                    @else
                        <button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="Cerrar"></button>
                    @endif
                </div>
                <div class="modal-body">
                    <label class="form-label" for="panol-context-select">Pañoles autorizados</label>
                    <select class="form-select" id="panol-context-select" name="panol_id" required>
                        @foreach($availableContexts as $membership)
                            <option value="{{ $membership->panol_id }}" @selected($membership->panol_id === $panol->id)>{{ $membership->panol->nombre }} · {{ $membership->puede_operar_prestamos ? 'operador' : 'consulta' }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="modal-footer"><button class="btn btn-outline-primary" type="button" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary" type="submit">Continuar</button></div>
            </form>
        </div></div>
    </div>
@endif
