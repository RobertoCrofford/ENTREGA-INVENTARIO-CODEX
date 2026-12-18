@extends('layouts.app')

@section('title', 'Mostrador · Pañol · Inventario Institucional')

@section('content')
<section class="panol-page panol-circulation-page" data-server-now="{{ $serverNow }}" data-initial-mode="{{ $activeMode }}">
    <nav class="panol-breadcrumb" aria-label="Ruta de navegación"><ol><li><a href="{{ route('dashboard') }}">Inventario</a></li><li><a href="{{ route('panoles.index') }}">Pañol</a></li><li aria-current="page">Mostrador</li></ol></nav>
    <header class="panol-heading">
        <div><span class="panol-eyebrow">{{ $panol->nombre }}</span><h1>Mostrador</h1><p>Registra préstamos y devoluciones por alumno y material.</p></div>
        <div class="panol-heading-actions">
            <details class="panol-counter-mobile-actions">
                <summary class="btn btn-outline-primary" aria-label="Acciones del mostrador"><i class="bi bi-three-dots" aria-hidden="true"></i><span class="visually-hidden">Acciones del mostrador</span></summary>
                <div class="panol-counter-mobile-menu">
                    <a class="btn btn-outline-primary" href="{{ route('panoles.circulation.history', $panol) }}">Historial</a>
                    <a class="btn btn-outline-primary" href="{{ route('panoles.circulation.history', [$panol, 'estado' => 'vencido']) }}">Vencidos</a>
                    <button class="btn btn-outline-primary" type="button" data-open-counter-followup>Seguimiento</button>
                </div>
            </details>
            <details class="panol-card panol-circulation-followup" data-circulation-followup>
                <summary class="btn btn-outline-primary panol-circulation-followup-summary" aria-label="Seguimiento de préstamos e incidencias" title="Seguimiento">Seguimiento</summary>
                <div class="panol-circulation-followup-body" role="region" tabindex="-1" aria-label="Préstamos abiertos e incidencias">
                    <button class="btn btn-outline-primary panol-counter-followup-close" type="button" data-close-counter-followup>Cerrar seguimiento</button>
                    <section class="panol-circulation-loans" aria-labelledby="loans-title" data-open-loan-list>
                        <h3 id="loans-title">Préstamos abiertos · {{ $openLoans->count() }}</h3>
                        @forelse($openLoans as $loan)
                            @php($dueLocal = \Carbon\CarbonImmutable::createFromFormat('Y-m-d H:i:s', $loan->getRawOriginal('vence_at'), 'UTC')->setTimezone('America/Santiago'))
                            @php($loanOverdue = $dueLocal->lessThanOrEqualTo(\Carbon\CarbonImmutable::parse($serverNow)->setTimezone('America/Santiago')))
                            <article class="panol-loan-row"><div><strong>{{ $loan->student->nombre }}</strong><span>{{ $loan->items->map(fn($item) => $item->tipo === 'unidad' ? ($item->unit?->material?->categoria ?? 'Unidad') : ($item->stock?->material?->categoria ?? 'Material').' · '.$item->cantidad.' unidades')->join(' · ') }}</span><small>Devolución {{ $dueLocal->format('d-m-Y H:i') }} · {{ $loanOverdue ? 'Vencido' : 'Pendiente' }}</small></div></article>
                        @empty <div class="panol-empty">No hay préstamos abiertos.</div>@endforelse
                        <a class="btn btn-link" href="{{ route('panoles.circulation.history', $panol) }}">Ver historial</a>
                    </section>
                    @if($canResolveIncidents)<section class="panol-circulation-incidents" aria-labelledby="incidents-title">
                        <h3 id="incidents-title">Incidencias por resolver · {{ $incidents->count() }}</h3>
                        @forelse($incidents as $incident)<article class="panol-loan-row"><div><strong>{{ $incident->item->loan->student->nombre }} · {{ $incident->item->material_snapshot }}</strong><span>{{ $incident->detalle }}</span></div><form method="POST" action="{{ route('panoles.circulation.incidents.resolve', [$panol, $incident]) }}">@csrf<label class="visually-hidden" for="resolve-{{ $incident->id }}">Resolución</label><input class="form-control" id="resolve-{{ $incident->id }}" name="resolucion" maxlength="500" placeholder="Acción verificada" required><label><input type="checkbox" name="confirma_utilizable" value="1" required> Confirmo que está utilizable</label><button class="btn btn-outline-primary" type="submit">Liberar material</button></form></article>
                        @empty <div class="panol-empty">No hay incidencias pendientes.</div>@endforelse
                    </section>@endif
                </div>
            </details>
            <a class="btn btn-outline-primary" href="{{ route('panoles.circulation.history', $panol) }}">Historial</a>
            <a class="btn btn-outline-primary" href="{{ route('panoles.circulation.history', [$panol, 'estado' => 'vencido']) }}">Vencidos</a>
        </div>
    </header>
    @include('panol._section-nav', ['panol' => $panol, 'contextCount' => $contextCount, 'activeSection' => 'circulation'])
    <nav class="panol-operation-modes" aria-label="Tipo de operación"><button type="button" data-circulation-mode="prestar" aria-pressed="{{ $activeMode === 'prestar' ? 'true' : 'false' }}"><i class="bi bi-arrow-up-right-square-fill" aria-hidden="true"></i>Prestar</button><button type="button" data-circulation-mode="devolver" aria-pressed="{{ $activeMode === 'devolver' ? 'true' : 'false' }}"><i class="bi bi-arrow-down-left-square-fill" aria-hidden="true"></i>Devolver</button></nav>
    @if(session('success'))<div class="alert alert-success" role="status">{{ session('success') }}</div>@endif
    @if($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif

    <div class="panol-circulation-grid" data-mode-panel="prestar">
        <div class="panol-circulation-workflow">
            <section class="panol-card panol-circulation-card" aria-labelledby="student-title">
                <header class="panol-card-header"><div><span class="panol-eyebrow">IDENTIFICAR</span><h2 id="student-title">Alumno</h2></div><span class="panol-circulation-meta">Por RUT</span></header>
                <form class="panol-student-lookup" method="POST" action="{{ route('panoles.circulation.students.lookup', $panol) }}" data-local-submit data-lookup-url="{{ route('panoles.circulation.students.lookup', $panol) }}" data-register-url="{{ route('panoles.circulation.students.store', $panol) }}">
                    @csrf
                    <div class="panol-inline-fields"><div><label class="form-label" for="student-rut">RUT del alumno</label><input class="form-control" id="student-rut" name="rut" inputmode="text" autocomplete="off" maxlength="20" placeholder="12.345.678-9" aria-describedby="student-rut-help" required></div><button class="btn btn-outline-primary" type="submit">Buscar alumno</button></div>
                    <input type="hidden" name="alumno_id" data-student-id>
                </form>
                <p id="student-rut-help" class="panol-subtle panol-circulation-help">Escanea o escribe el RUT y presiona Enter.</p>
                <div class="panol-student-result" data-student-result hidden role="group" aria-label="Alumno seleccionado">
                    <div><strong data-student-name></strong><small data-student-rut></small></div>
                    <button class="btn btn-link" type="button" data-change-student>Cambiar</button>
                </div>
                <div class="visually-hidden" data-student-feedback role="status" aria-live="polite"></div>
                <div class="alert alert-danger panol-operation-alert panol-student-alert" data-student-alert role="alert" hidden><strong data-student-alert-title></strong><p data-student-alert-message></p></div>
                <div class="panol-overdue-alert" data-overdue-alert role="alert" hidden>
                    <strong>Préstamo nuevo bloqueado por atraso</strong>
                    <p><span data-overdue-count></span> · <span data-overdue-label></span> <span data-overdue-due></span>. Puedes recibir la devolución o consultar el historial.</p>
                    <div class="panol-overdue-actions"><button class="btn btn-outline-primary" type="button" data-overdue-return>Ir a devolver</button><a class="btn btn-outline-primary" href="{{ route('panoles.circulation.history', $panol) }}">Ver historial</a></div>
                </div>
                <div class="panol-student-register" data-student-register hidden>
                    <strong>Registro mínimo de alumno</strong>
                    <p>El encargado autorizado registra RUT y nombre para continuar.</p>
                    <label class="form-label" for="student-name">Nombre completo</label>
                    <input class="form-control" id="student-name" name="nombre_alumno" maxlength="180" autocomplete="name" placeholder="Nombre y apellido">
                    <div class="panol-student-register-actions"><button class="btn btn-primary" type="button" data-register-student>Registrar y continuar</button><button class="btn btn-outline-primary" type="button" data-cancel-student-registration>Cancelar</button></div>
                </div>
            </section>

            <section class="panol-card panol-circulation-card" aria-labelledby="material-title">
                <header class="panol-card-header"><div><span class="panol-eyebrow">SELECCIONAR</span><h2 id="material-title">Material</h2></div><span class="panol-circulation-meta">Disponible para préstamo</span></header>
                <form class="panol-material-search" data-local-submit data-material-search><div class="panol-inline-fields"><div><label class="form-label" for="material-query">Código del material</label><input class="form-control" id="material-query" type="search" autocomplete="off" placeholder="Escanea o escribe el código" aria-describedby="material-query-help"></div><button class="btn btn-outline-primary" type="submit">Agregar material</button></div></form>
                <p id="material-query-help" class="panol-subtle panol-circulation-help">Enter procesa solo el campo activo. La confirmación es independiente.</p>
                <div class="visually-hidden" data-material-feedback role="status" aria-live="polite"></div>
                <div class="alert alert-danger panol-operation-alert" data-material-alert role="alert" hidden></div>
                <form id="checkout-form" method="POST" action="{{ route('panoles.circulation.loans.store', $panol) }}" class="panol-checkout-form">
                    @csrf
                    <input type="hidden" name="alumno_id" value="" data-checkout-student-id><input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}"><input type="hidden" name="items[0][id]" value="" data-selected-item-id><input type="hidden" name="items[0][cantidad]" value="1" data-selected-quantity>
                    <div class="panol-material-options" data-material-options hidden>
                        @foreach($units as $unit)
                            <label class="panol-material-option" data-material-option data-code="{{ mb_strtolower($unit->codigo_instituto ?? '') }}" data-search="{{ mb_strtolower(($unit->codigo_instituto ?? '').' '.$unit->serial.' '.$unit->material->categoria.' '.$unit->material->marca.' '.$unit->material->modelo.' '.$unit->location->nombre) }}">
                                <input type="radio" name="items[0][tipo]" value="unidad" data-kind="unidad" data-id="{{ $unit->id }}" data-label="{{ $unit->material->categoria }}" data-detail="{{ ($unit->codigo_instituto ? 'Código '.$unit->codigo_instituto : ($unit->serial ? 'Serial '.$unit->serial : 'Unidad individual')).' · Ubicación '.$unit->location->nombre }}">
                                <span><strong>{{ $unit->material->categoria }}</strong><small>{{ $unit->material->marca }} {{ $unit->material->modelo }} · {{ $unit->location->nombre }} · {{ $unit->codigo_instituto ?: $unit->serial ?: 'Unidad identificada' }}</small></span><span class="panol-status">Unidad</span>
                            </label>
                        @endforeach
                        @foreach($stocks as $stock)
                            <label class="panol-material-option" data-material-option data-search="{{ mb_strtolower($stock->material->categoria.' '.$stock->material->marca.' '.$stock->material->modelo.' '.$stock->location->nombre) }}">
                                <input type="radio" name="items[0][tipo]" value="saldo" data-kind="saldo" data-id="{{ $stock->id }}" data-label="{{ $stock->material->categoria }}" data-detail="{{ trim($stock->material->marca.' '.$stock->material->modelo).' · Ubicación '.$stock->location->nombre }}">
                                <span><strong>{{ $stock->material->categoria }}</strong><small>{{ $stock->material->marca }} {{ $stock->material->modelo }} · {{ $stock->location->nombre }}</small></span>
                                <span class="panol-stock-quantity">{{ $stock->available_quantity }} disponibles
                                    <input class="form-control" type="number" min="1" max="{{ $stock->available_quantity }}" value="1" aria-label="Cantidad a entregar" data-quantity data-id="{{ $stock->id }}">
                                </span>
                            </label>
                        @endforeach
                    </div>
                    <button class="btn btn-outline-primary panol-add-selected" type="button" data-add-selected hidden>Agregar cantidad</button>
                    <div class="panol-selected-material" data-selected-material hidden role="group" aria-label="Material seleccionado"><strong data-selected-name></strong><small data-selected-detail></small><span data-selected-quantity-wrap hidden><label class="visually-hidden" for="selected-stock-quantity">Cantidad a entregar</label><input class="form-control" type="number" id="selected-stock-quantity" min="1" value="1" data-selected-stock-quantity></span><button type="button" class="btn btn-link panol-selected-count" data-change-material aria-label="Cambiar material seleccionado" title="Cambiar material"><span data-selected-count></span></button></div>
                </form>
            </section>
        </div>

        <aside class="panol-card panol-circulation-summary" aria-label="Resumen de la operación" data-operation-summary>
            <span class="panol-eyebrow">{{ $panol->nombre }}</span><h2>Resumen · Prestar</h2><dl><dt>Alumno</dt><dd data-summary-student>Sin identificar</dd><dt>Material seleccionado</dt><dd data-summary-material>Ninguno</dd><dt>Devolver hasta</dt><dd data-summary-due>Sin definir</dd></dl>
            <div class="panol-circulation-due" data-checkout-due hidden><label class="form-label" for="due-display">Fecha y hora local de devolución (DD-MM-AAAA HH:mm)</label><input class="form-control" type="text" id="due-display" value="{{ $defaultDue }}" form="checkout-form" inputmode="text" autocomplete="off" placeholder="10-12-2026 18:00" pattern="[0-9]{2}-[0-9]{2}-[0-9]{4} [0-9]{2}:[0-9]{2}" aria-describedby="due-help" required><input type="hidden" id="due-at" name="vence_at" form="checkout-form"><small id="due-help">Hora local de Santiago · formato 24 horas</small></div><hr><p class="panol-subtle" id="checkout-confirm-hint" data-summary-hint>Identifica al alumno y selecciona un material.</p><button class="btn btn-primary panol-circulation-confirm" type="submit" form="checkout-form" aria-describedby="checkout-confirm-hint" disabled data-confirm-loan>Confirmar préstamo</button>
        </aside>
    </div>

    <div class="panol-circulation-grid" data-mode-panel="devolver" hidden>
        <div class="panol-circulation-workflow">
            <section class="panol-card panol-circulation-card" aria-labelledby="return-student-title">
                <header class="panol-card-header"><div><span class="panol-eyebrow">IDENTIFICAR</span><h2 id="return-student-title">Alumno</h2></div><span class="panol-circulation-meta">Por RUT</span></header>
                <form class="panol-return-search" data-local-submit data-return-search-student data-lookup-url="{{ route('panoles.circulation.returns.lookup', $panol) }}">
                    @csrf
                    <div class="panol-inline-fields"><div><label class="form-label" for="return-rut">RUT del alumno</label><input class="form-control" id="return-rut" name="rut" inputmode="text" autocomplete="off" maxlength="20" placeholder="12.345.678-9" aria-describedby="return-rut-help"></div><button class="btn btn-outline-primary" type="submit">Buscar alumno</button></div>
                </form>
                <p id="return-rut-help" class="panol-subtle panol-circulation-help">Escanea o escribe el RUT y presiona Enter.</p>
                <div class="alert alert-danger panol-operation-alert" data-return-student-alert role="alert" hidden></div>
                <div class="panol-student-result" data-return-student-result hidden role="group" aria-label="Alumno identificado para devolución"><div><strong data-return-student-name></strong><small data-return-student-meta></small></div><button class="btn btn-link" type="button" data-return-change-student>Cambiar</button></div>
            </section>
            <section class="panol-card panol-circulation-card" aria-labelledby="return-material-title">
                <header class="panol-card-header"><div><span class="panol-eyebrow">RECIBIR</span><h2 id="return-material-title">Material</h2></div><span class="panol-circulation-meta">Préstamos abiertos</span></header>
                <form class="panol-return-search" data-local-submit data-return-search-code data-lookup-url="{{ route('panoles.circulation.returns.lookup', $panol) }}">
                    @csrf
                    <div class="panol-inline-fields"><div><label class="form-label" for="return-code">Código del material</label><input class="form-control" id="return-code" name="material" type="search" maxlength="120" autocomplete="off" placeholder="Escanea o escribe el código" aria-describedby="return-code-help" title="Código, serial o material"></div><button class="btn btn-outline-primary" type="submit">Buscar préstamo</button></div>
                </form>
                <p id="return-code-help" class="panol-subtle panol-circulation-help">Enter procesa solo el campo activo. La confirmación es independiente.<span class="visually-hidden"> Puedes buscar por código, serial o nombre del material.</span></p>
                <div class="visually-hidden" data-return-feedback role="status" aria-live="polite"></div>
                <div class="alert alert-danger panol-operation-alert" data-return-alert role="alert" hidden></div>
                <div class="panol-return-results" data-return-results role="group" aria-label="Préstamos encontrados" hidden></div>
                <div class="panol-selected-material panol-return-selected" data-return-selected hidden role="status">
                    <div><strong data-return-selected-name></strong><small data-return-selected-material></small></div><span class="panol-status" data-return-selected-status></span>
                </div>
                <form id="return-confirm-form" class="panol-return-confirm" method="POST" action="#" data-return-form>
                    @csrf
                    <input type="hidden" name="idempotency_key" value="">
                    <div class="panol-return-condition-controls" data-return-controls hidden>
                        <div class="panol-return-condition-fields">
                            <div><label class="form-label" for="return-condition">Condición al recibir</label><select class="form-select" id="return-condition" name="condicion" disabled><option value="utilizable">Íntegra y utilizable</option><option value="incidencia">Con incidencia</option></select></div>
                            <div data-return-incident hidden><label class="form-label" for="return-detail">Detalle de la incidencia</label><input class="form-control" id="return-detail" name="detalle" maxlength="500" placeholder="Describe el daño observado" disabled></div>
                        </div>
                        <div class="panol-return-condition-note" data-return-condition-note role="status" hidden><strong>Fuera de disponibilidad</strong>Al confirmar, el bien quedará fuera de disponibilidad hasta su revisión.</div>
                    </div>
                </form>
            </section>
        </div>
        <aside class="panol-card panol-circulation-summary" aria-label="Resumen de la devolución" data-return-summary>
            <span class="panol-eyebrow">{{ $panol->nombre }}</span><h2>Resumen · Devolver</h2>
            <dl><dt>Alumno</dt><dd data-return-student>Sin identificar</dd><dt>Material seleccionado</dt><dd data-return-material>Ninguno</dd><dt>Condición de recepción</dt><dd data-return-status>Pendiente</dd></dl>
            <hr><p class="panol-subtle">Revisa los datos antes de confirmar.</p><button class="btn btn-primary panol-circulation-confirm" type="submit" form="return-confirm-form" disabled data-confirm-return>Confirmar devolución</button>
        </aside>
    </div>

</section>
@endsection

@push('scripts')
<script>
(() => {
    const root = document.querySelector('.panol-circulation-page');
    const menu = root?.querySelector('.panol-counter-mobile-actions');
    const followup = root?.querySelector('[data-circulation-followup]');
    if (!menu || !followup) return;
    menu.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape' || !menu.open) return;
        event.preventDefault();
        menu.open = false;
        (matchMedia('(max-width: 767.98px)').matches ? menu.querySelector('summary') : followup.querySelector('summary')).focus();
    });
    menu.querySelector('[data-open-counter-followup]').addEventListener('click', () => {
        menu.open = false;
        followup.open = true;
        followup.querySelector('.panol-circulation-followup-body').focus();
    });
    followup.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape' || !followup.open) return;
        event.preventDefault();
        followup.open = false;
        (matchMedia('(max-width: 767.98px)').matches ? menu.querySelector('summary') : followup.querySelector('summary')).focus();
    });
    followup.querySelector('[data-close-counter-followup]').addEventListener('click', () => {
        followup.open = false;
        menu.querySelector('summary').focus();
    });
})();
</script>
<script>
(() => {
    const root = document.querySelector('.panol-circulation-page');
    const lookup = root?.querySelector('.panol-student-lookup');
    if (!lookup) return;
    const rut = lookup.querySelector('[name="rut"]');
    const registerPanel = root.querySelector('[data-student-register]');
    const registerName = registerPanel.querySelector('#student-name');
    const result = root.querySelector('[data-student-result]');
    const studentName = root.querySelector('[data-student-name]');
    const studentRut = root.querySelector('[data-student-rut]');
    const studentFeedback = root.querySelector('[data-student-feedback]');
    const studentAlert = root.querySelector('[data-student-alert]');
    const studentAlertTitle = root.querySelector('[data-student-alert-title]');
    const studentAlertMessage = root.querySelector('[data-student-alert-message]');
    const overdueAlert = root.querySelector('[data-overdue-alert]');
    const overdueDue = root.querySelector('[data-overdue-due]');
    const studentId = lookup.querySelector('[data-student-id]');
    const checkoutStudent = root.querySelector('[data-checkout-student-id]');
    const confirm = root.querySelector('[data-confirm-loan]');
    const summaryHint = root.querySelector('[data-summary-hint]');
    const summaryStudent = root.querySelector('[data-summary-student]');
    const materialSearch = root.querySelector('[data-material-search]');
    const materialQuery = root.querySelector('#material-query');
    const materialFeedback = root.querySelector('[data-material-feedback]');
    const materialAlert = root.querySelector('[data-material-alert]');
    root.querySelector('[data-overdue-return]').addEventListener('click', () => {
        const returnForm = root.querySelector('[data-return-search-student]');
        returnForm.querySelector('[name="rut"]').value = rut.value;
        root.querySelector('[data-circulation-mode="devolver"]').click();
        returnForm.requestSubmit();
    });
    let selectedStudent = null;
    let studentOverdue = false;
    let requestSequence = 0;
    let requestedRut = '';
    const invalidateStudent = () => {
        selectedStudent = null;
        studentOverdue = false;
        result.classList.remove('is-warning');
        result.hidden = true;
        studentName.textContent = '';
        studentRut.textContent = '';
        studentFeedback.textContent = '';
        studentAlert.hidden = true;
        studentAlertTitle.textContent = '';
        studentAlertMessage.textContent = '';
        overdueAlert.hidden = true;
        overdueDue.textContent = '';
        studentId.value = '';
        checkoutStudent.value = '';
        confirm.disabled = true;
        summaryStudent.textContent = 'Sin identificar';
        materialSearch.querySelectorAll('input, button').forEach((control) => { control.disabled = false; });
        updateSelection();
    };
    const request = async (url, body) => {
        const response = await fetch(url, {method: 'POST', headers: {'Accept':'application/json','Content-Type':'application/json','X-CSRF-TOKEN':lookup.querySelector('[name="_token"]').value}, body: JSON.stringify(body)});
        const data = await response.json();
        if (!response.ok) throw new Error(data.message || 'No fue posible completar la acción.');
        return data;
    };
    const showStudentAlert = (message, title = 'No se pudo identificar al alumno.') => {
        studentAlertTitle.textContent = title;
        studentAlertMessage.textContent = message;
        studentAlert.hidden = !message;
    };
    const setStudent = (data) => {
        selectedStudent = data.student;
        studentOverdue = Boolean(data.overdue);
        studentId.value = selectedStudent.id;
        checkoutStudent.value = selectedStudent.id;
        const normalizedRut = selectedStudent.rut || '';
        const body = normalizedRut.slice(0, -1);
        const formattedRut = body ? `${body.replace(/\B(?=(\d{3})+(?!\d))/g, '.')}-${normalizedRut.slice(-1)}` : normalizedRut;
        result.hidden = false;
        studentName.textContent = selectedStudent.name;
        studentRut.textContent = 'RUT ' + formattedRut;
        studentFeedback.textContent = data.overdue
            ? 'Alumno identificado con un préstamo vencido pendiente.'
            : 'Alumno identificado.';
        studentAlert.hidden = true;
        studentAlertTitle.textContent = '';
        studentAlertMessage.textContent = '';
        registerPanel.hidden = true;
        summaryStudent.textContent = selectedStudent.name;
        materialSearch.querySelectorAll('input, button').forEach((control) => { control.disabled = Boolean(data.overdue); });
        if (data.overdue) {
            const count = Number(data.overdue_remaining_count);
            root.querySelector('[data-overdue-count]').textContent = count === 1 ? '1 material pendiente' : `${count} materiales pendientes`;
            root.querySelector('[data-overdue-label]').textContent = count === 1 ? 'venció el' : 'vencimiento más antiguo:';
            overdueDue.textContent = data.overdue_due.replace(' · ', ' a las ');
            overdueAlert.hidden = false;
        } else {
            materialQuery.focus();
        }
        updateSelection();
    };
    root.querySelector('[data-change-student]').addEventListener('click', () => {
        requestSequence++;
        requestedRut = '';
        rut.value = '';
        registerPanel.hidden = true;
        invalidateStudent();
        rut.focus();
    });
    root.querySelector('[data-cancel-student-registration]').addEventListener('click', () => {
        registerPanel.hidden = true;
        registerName.value = '';
        studentAlert.hidden = true;
        studentAlertTitle.textContent = '';
        studentAlertMessage.textContent = '';
        rut.focus();
    });
    rut.addEventListener('input', () => {
        if (rut.value !== requestedRut) {
            requestSequence++;
            invalidateStudent();
            registerPanel.hidden = true;
            showStudentAlert('Busca de nuevo para confirmar que el alumno corresponde al RUT ingresado.');
            result.classList.remove('is-warning');
        }
    });
    lookup.addEventListener('submit', async (event) => {
        event.preventDefault();
        invalidateStudent();
        requestedRut = rut.value;
        const thisRequest = ++requestSequence;
        registerPanel.hidden = true;
        try {
            const data = await request(lookup.dataset.lookupUrl, {rut: rut.value});
            if (thisRequest !== requestSequence || requestedRut !== rut.value) return;
            if (data.found) setStudent(data);
            else { selectedStudent = null; checkoutStudent.value = ''; showStudentAlert('Verifica el RUT o registra los datos mínimos para continuar.', 'Alumno no encontrado'); registerPanel.hidden = false; registerName.focus(); }
        } catch (error) { if (thisRequest === requestSequence && requestedRut === rut.value) { showStudentAlert(error.message); registerPanel.hidden = true; rut.focus(); } }
    });
    root.querySelector('[data-register-student]').addEventListener('click', async () => {
        const thisRequest = ++requestSequence;
        const submittedRut = rut.value;
        invalidateStudent();
        try { const data = await request(lookup.dataset.registerUrl, {rut: submittedRut, nombre: registerName.value}); if (thisRequest === requestSequence && submittedRut === rut.value) setStudent(data); }
        catch (error) { if (thisRequest === requestSequence && submittedRut === rut.value) { showStudentAlert(error.message); rut.focus(); } }
    });
    registerName.addEventListener('keydown', (event) => { if (event.key === 'Enter') event.preventDefault(); });
    const options = [...root.querySelectorAll('[data-material-option]')];
    const selectedMaterialCard = root.querySelector('[data-selected-material]');
    const selectedQuantityWrap = root.querySelector('[data-selected-quantity-wrap]');
    const selectedStockQuantity = root.querySelector('[data-selected-stock-quantity]');
    const addSelected = root.querySelector('[data-add-selected]');
    let materialCommitted = false;
    const updateSelection = () => {
        const chosen = root.querySelector('[data-material-options] input:checked');
        const due = root.querySelector('#due-display');
        const dueControl = root.querySelector('[data-checkout-due]');
        const selectedQuantity = root.querySelector('[data-selected-quantity]');
        const selectedId = root.querySelector('[data-selected-item-id]');
        const stock = chosen?.dataset.kind === 'saldo';
        const stockInput = stock ? chosen.closest('[data-material-option]').querySelector('[data-quantity]') : null;
        const quantity = Number(stock ? (materialCommitted ? selectedStockQuantity.value : stockInput.value) : 1);
        const quantityValid = Number.isInteger(quantity) && quantity >= 1 && (!stockInput || quantity <= Number(stockInput.max));
        const ready = Boolean(selectedStudent && !studentOverdue && materialCommitted && quantityValid);
        dueControl.hidden = !ready;
        selectedQuantity.value = quantityValid ? String(quantity) : '';
        selectedId.value = materialCommitted && quantityValid ? (chosen?.dataset.id || '') : '';
        confirm.disabled = !ready;
        summaryHint.textContent = studentOverdue
            ? 'Entrega bloqueada por atraso. Las devoluciones siguen disponibles.'
            : (ready ? 'Revisa los datos antes de confirmar.' : 'Identifica al alumno y selecciona un material.');
        addSelected.hidden = !chosen || materialCommitted || !stock;
        selectedQuantityWrap.hidden = !materialCommitted || !stock;
        if (stock && materialCommitted) selectedStockQuantity.max = stockInput.max;
        const quantityLabel = `${quantity} ${quantity === 1 ? 'unidad' : 'unidades'}`;
        root.querySelector('[data-summary-material]').textContent = materialCommitted && chosen ? `${chosen.dataset.label} · ${quantityLabel}` : 'Ninguno';
        root.querySelector('[data-summary-due]').textContent = ready && due.value ? due.value.replace(' ', ' · ') + ' (hora local)' : 'Sin definir';
        if (materialCommitted && chosen) {
            const details = chosen.dataset.detail;
            root.querySelector('[data-selected-name]').textContent = chosen.closest('[data-material-option]').querySelector('strong').textContent;
            root.querySelector('[data-selected-detail]').textContent = `${details} · ${quantityLabel}`;
            root.querySelector('[data-selected-count]').textContent = `Seleccionado · ${quantity}`;
        }
    };
    const commitMaterial = () => {
        const chosen = root.querySelector('[data-material-options] input:checked');
        if (!chosen) return;
        if (chosen.dataset.kind === 'saldo') {
            const quantity = chosen.closest('[data-material-option]').querySelector('[data-quantity]');
            const amount = Number(quantity.value);
            if (!Number.isInteger(amount) || amount < 1 || amount > Number(quantity.max)) {
                quantity.setCustomValidity('Ingresa una cantidad disponible para préstamo.');
                quantity.reportValidity();
                quantity.focus();
                return;
            }
            selectedStockQuantity.value = String(amount);
            selectedStockQuantity.max = quantity.max;
        }
        materialCommitted = true;
        selectedMaterialCard.hidden = false;
        root.querySelector('[data-material-options]').hidden = true;
        options.forEach((option) => { option.hidden = true; });
        updateSelection();
        materialFeedback.textContent = 'Material seleccionado. La confirmación permanece separada.';
        materialAlert.hidden = true;
        materialAlert.textContent = '';
        materialQuery.value = '';
        materialQuery.focus();
    };
    materialQuery.addEventListener('input', () => {
        if (!materialCommitted || materialQuery.value.trim() === '') return;
        materialCommitted = false;
        selectedMaterialCard.hidden = true;
        const selected = root.querySelector('[data-material-options] input:checked');
        if (selected) selected.checked = false;
        root.querySelector('[data-material-options]').hidden = true;
        options.forEach((option) => { option.hidden = true; });
        updateSelection();
    });
    materialSearch.addEventListener('submit', (event) => {
        event.preventDefault();
        const term = materialQuery.value.trim().toLocaleLowerCase('es-CL');
        if (!term) return;
        if (materialCommitted) {
            materialFeedback.textContent = 'Esta operación ya tiene un material seleccionado. Usa Cambiar para reemplazarlo.';
            materialAlert.textContent = materialFeedback.textContent;
            materialAlert.hidden = false;
            materialQuery.value = '';
            materialQuery.focus();
            return;
        }
        materialAlert.hidden = true;
        materialAlert.textContent = '';
        options.forEach(option => { option.hidden = term === '' || !option.dataset.search.includes(term); });
        const matching = options.filter(option => !option.hidden);
        root.querySelector('[data-material-options]').hidden = matching.length === 0;
        const firstVisible = options.find(option => !option.hidden);
        if (firstVisible) {
            if (matching.length === 1) {
                if (firstVisible.dataset.code && firstVisible.dataset.code === term) {
                    firstVisible.querySelector('input[type="radio"]').checked = true;
                    commitMaterial();
                } else {
                    firstVisible.querySelector('input[type="radio"]').focus();
                }
            } else {
                firstVisible.querySelector('input[type="radio"]').focus();
            }
        } else {
            materialFeedback.textContent = 'No encontramos material disponible con ese dato.';
            materialAlert.textContent = materialFeedback.textContent;
            materialAlert.hidden = false;
            materialQuery.focus();
        }
    });
    root.querySelector('[data-material-options]').addEventListener('change', (event) => {
        if (event.target.matches('input[type="radio"]')) {
            if (event.target.dataset.kind === 'saldo') {
                addSelected.hidden = false;
                addSelected.focus();
            } else {
                commitMaterial();
            }
        }
    });
    addSelected.addEventListener('click', commitMaterial);
    root.querySelector('[data-change-material]').addEventListener('click', () => {
        materialCommitted = false;
        selectedMaterialCard.hidden = true;
        materialQuery.value = '';
        root.querySelector('[data-material-options]').hidden = true;
        const selected = root.querySelector('[data-material-options] input:checked');
        if (selected) selected.checked = false;
        options.forEach(option => { option.hidden = true; });
        materialFeedback.textContent = '';
        materialAlert.textContent = '';
        materialAlert.hidden = true;
        materialQuery.focus();
        updateSelection();
    });
    root.querySelector('#due-display').addEventListener('change', updateSelection);
    root.querySelectorAll('[data-quantity]').forEach(input => input.addEventListener('change', updateSelection));
    selectedStockQuantity.addEventListener('input', updateSelection);
    root.querySelector('#due-display').addEventListener('input', () => root.querySelector('#due-display').setCustomValidity(''));
    root.querySelector('#checkout-form').addEventListener('submit', (event) => {
        const input = root.querySelector('#due-display');
        const match = input.value.trim().match(/^(\d{2})-(\d{2})-(\d{4}) (\d{2}):(\d{2})$/);
        if (!match) { event.preventDefault(); input.setCustomValidity('Usa el formato DD-MM-AAAA HH:mm.'); input.reportValidity(); input.focus(); return; }
        const [, day, month, year, hour, minute] = match;
        const local = new Date(Number(year), Number(month) - 1, Number(day), Number(hour), Number(minute));
        if (local.getFullYear() !== Number(year) || local.getMonth() !== Number(month) - 1 || local.getDate() !== Number(day) || Number(hour) > 23 || Number(minute) > 59) {
            event.preventDefault(); input.setCustomValidity('Indica una fecha y hora local válida.'); input.reportValidity(); input.focus(); return;
        }
        input.setCustomValidity('');
        root.querySelector('#due-at').value = `${year}-${month}-${day}T${hour}:${minute}`;
    });
    root.querySelectorAll('.panol-return-form').forEach(form => {
        const condition = form.querySelector('[name="condicion"]');
        const detail = form.querySelector('[name="detalle"]');
        const updateCondition = () => { const required = condition.value === 'incidencia'; detail.required = required; detail.setAttribute('aria-required', String(required)); };
        condition.addEventListener('change', updateCondition); updateCondition();
        form.addEventListener('keydown', event => { if (event.key === 'Enter' && event.target.tagName !== 'BUTTON') event.preventDefault(); });
    });
    root.querySelector('#checkout-form').addEventListener('keydown', event => { if (event.key === 'Enter' && event.target.tagName !== 'BUTTON') event.preventDefault(); });
    updateSelection();
})();
</script>
<script>
(() => {
    const root = document.querySelector('.panol-circulation-page');
    if (!root) return;
    const buttons = [...root.querySelectorAll('[data-circulation-mode]')];
    const panels = [...root.querySelectorAll('[data-mode-panel]')];
    const switchMode = (mode, focusSelector = null) => {
        const active = mode === 'devolver' ? 'devolver' : 'prestar';
        panels.forEach((panel) => { panel.hidden = panel.dataset.modePanel !== active; });
        buttons.forEach((button) => button.setAttribute('aria-pressed', String(button.dataset.circulationMode === active)));
        const url = new URL(window.location.href);
        url.searchParams.set('modo', active);
        window.history.replaceState(null, '', url);
        if (focusSelector) root.querySelector(focusSelector)?.focus();
    };
    buttons.forEach((button) => button.addEventListener('click', () => {
        switchMode(button.dataset.circulationMode, button.dataset.circulationMode === 'devolver' ? '#return-rut' : '#student-rut');
    }));
    root.querySelectorAll('[data-open-return-mode]').forEach((button) => button.addEventListener('click', () => switchMode('devolver', '#return-rut')));
    switchMode(root.dataset.initialMode || 'prestar');

    const studentForm = root.querySelector('[data-return-search-student]');
    const codeForm = root.querySelector('[data-return-search-code]');
    const results = root.querySelector('[data-return-results]');
    const feedback = root.querySelector('[data-return-feedback]');
    const returnAlert = root.querySelector('[data-return-alert]');
    const studentAlert = root.querySelector('[data-return-student-alert]');
    const returnForm = root.querySelector('[data-return-form]');
    const selectedPanel = root.querySelector('[data-return-selected]');
    const returnControls = root.querySelector('[data-return-controls]');
    const codeInput = codeForm.querySelector('[name="material"]');
    const studentResult = root.querySelector('[data-return-student-result]');
    const studentName = root.querySelector('[data-return-student-name]');
    const studentMeta = root.querySelector('[data-return-student-meta]');
    const changeStudent = root.querySelector('[data-return-change-student]');
    const condition = root.querySelector('#return-condition');
    const detail = root.querySelector('#return-detail');
    const conditionNote = root.querySelector('[data-return-condition-note]');
    const confirm = root.querySelector('[data-confirm-return]');
    let searchSequence = 0;
    let selectedLoan = null;
    const verifiedRuts = new Map();

    const clearSelection = () => {
        selectedLoan = null;
        returnForm.action = '#';
        returnForm.querySelector('[name="idempotency_key"]').value = '';
        selectedPanel.hidden = true;
        returnControls.hidden = true;
        root.querySelector('[data-return-student]').textContent = 'Sin identificar';
        root.querySelector('[data-return-material]').textContent = 'Ninguno';
        root.querySelector('[data-return-status]').textContent = 'Pendiente';
        condition.disabled = true;
        condition.value = 'utilizable';
        detail.disabled = true;
        detail.required = false;
        detail.value = '';
        confirm.disabled = true;
        returnAlert.hidden = true;
        returnAlert.textContent = '';
        studentAlert.hidden = true;
        studentAlert.textContent = '';
        condition.dispatchEvent(new Event('change'));
    };
    const setStudentResult = (name, meta = '') => {
        studentResult.hidden = !name;
        studentResult.classList.toggle('is-warning', /vencido/i.test(meta));
        studentName.textContent = name || '';
        studentMeta.textContent = meta;
        changeStudent.hidden = !name;
    };
    const newUuid = () => {
        if (window.crypto?.randomUUID) return window.crypto.randomUUID();
        const bytes = new Uint8Array(16);
        window.crypto.getRandomValues(bytes);
        bytes[6] = (bytes[6] & 15) | 64;
        bytes[8] = (bytes[8] & 63) | 128;
        const hex = [...bytes].map((byte) => byte.toString(16).padStart(2, '0')).join('');
        return hex.slice(0, 8) + '-' + hex.slice(8, 12) + '-' + hex.slice(12, 16) + '-' + hex.slice(16, 20) + '-' + hex.slice(20);
    };
    const quantityLabel = (item) => item.cantidad + (item.cantidad === 1 ? ' unidad' : ' unidades');
    const materialName = (item) => item.material.split(' · ', 1)[0];
    const itemSummary = (items) => items.map((item) => item.material + ' · ' + quantityLabel(item) + ' · ' + item.ubicacion + (item.codigo ? ' · ' + item.codigo : '')).join(' / ');
    const itemDetail = (item) => [
        item.codigo ? 'Código ' + item.codigo : (item.serial ? 'Serial ' + item.serial : ''),
        'Ubicación ' + item.ubicacion,
        quantityLabel(item),
    ].filter(Boolean).join(' · ');
    const chooseLoan = (loan) => {
        selectedLoan = loan;
        returnForm.action = loan.return_url;
        returnForm.querySelector('[name="idempotency_key"]').value = newUuid();
        root.querySelector('[data-return-student]').textContent = loan.alumno;
        root.querySelector('[data-return-material]').textContent = loan.items.map(item => materialName(item) + ' · ' + quantityLabel(item)).join(' / ');
        root.querySelector('[data-return-status]').textContent = 'Íntegra y utilizable';
        root.querySelector('[data-return-selected-name]').textContent = loan.items.map(materialName).join(' / ');
        root.querySelector('[data-return-selected-material]').textContent = loan.items.map(itemDetail).join(' / ');
        root.querySelector('[data-return-selected-status]').textContent = loan.vencido ? 'Préstamo vencido' : 'Préstamo abierto';
        const verifiedRut = verifiedRuts.get(loan.id);
        const studentMeta = loan.vencido ? 'Préstamo vencido · devolución permitida.' : 'Préstamo abierto.';
        setStudentResult(loan.alumno, !loan.vencido && verifiedRut ? 'RUT ' + verifiedRut : studentMeta);
        selectedPanel.hidden = false;
        returnControls.hidden = false;
        condition.disabled = false;
        confirm.disabled = false;
        results.hidden = true;
        codeInput.value = '';
        feedback.textContent = 'Préstamo seleccionado. Revisa condición y material antes de registrar.';
        returnAlert.hidden = true;
        returnAlert.textContent = '';
        studentAlert.hidden = true;
        studentAlert.textContent = '';
        condition.dispatchEvent(new Event('change'));
        condition.focus();
    };
    const showAlert = (message, target = returnAlert) => {
        target.textContent = message;
        target.hidden = false;
    };
    const showLoans = (loans, student = null) => {
        results.replaceChildren();
        const firstOverdue = loans.find((loan) => loan.vencido);
        const resolvedStudent = student?.name || loans[0]?.alumno || '';
        const studentMessage = firstOverdue
            ? 'Préstamo vencido el ' + firstOverdue.vence_at + ' · puede recibir la devolución aquí.'
            : (loans.length ? 'Préstamo abierto · puede registrar la devolución aquí.' : 'No tiene préstamos abiertos en este pañol.');
        setStudentResult(resolvedStudent, resolvedStudent ? studentMessage : '');
        returnAlert.hidden = true;
        returnAlert.textContent = '';
        studentAlert.hidden = true;
        studentAlert.textContent = '';
        if (!loans.length) {
            results.hidden = true;
            const message = student?.name
                ? 'No encontramos préstamos abiertos con material pendiente para este alumno.'
                : 'No encontramos préstamos abiertos con material pendiente.';
            feedback.textContent = message;
            showAlert(message);
            return;
        }
        loans.forEach((loan) => {
            const article = document.createElement('article');
            article.className = 'panol-return-option';
            const content = document.createElement('div');
            const name = document.createElement('strong');
            name.textContent = loan.alumno;
            const material = document.createElement('small');
            material.textContent = itemSummary(loan.items);
            const due = document.createElement('small');
            due.textContent = 'Devolución ' + loan.vence_at + (loan.vencido ? ' · Vencido' : ' · Pendiente');
            const choose = document.createElement('button');
            choose.type = 'button';
            choose.className = 'btn btn-outline-primary';
            choose.textContent = 'Seleccionar préstamo';
            choose.setAttribute('aria-label', 'Seleccionar préstamo de ' + loan.alumno);
            choose.addEventListener('click', () => chooseLoan(loan));
            content.append(name, material, due);
            article.append(content, choose);
            results.append(article);
        });
        results.hidden = false;
        feedback.textContent = loans.length + (loans.length === 1 ? ' préstamo encontrado.' : ' préstamos encontrados.');
        results.querySelector('button')?.focus();
    };
    const bindSearch = (form, input, field) => {
        input.addEventListener('input', () => {
            searchSequence++;
            if (form === studentForm) verifiedRuts.clear();
            clearSelection();
            results.hidden = true;
            feedback.textContent = '';
            returnAlert.hidden = true;
            returnAlert.textContent = '';
            studentAlert.hidden = true;
            studentAlert.textContent = '';
            setStudentResult('', '');
        });
        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            const value = input.value.trim();
            if (!value) { input.focus(); return; }
            const sequence = ++searchSequence;
            clearSelection();
            results.hidden = true;
            feedback.textContent = 'Buscando préstamos…';
            returnAlert.hidden = true;
            returnAlert.textContent = '';
            try {
                const response = await fetch(form.dataset.lookupUrl, {
                    method: 'POST',
                    headers: {'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': form.querySelector('[name="_token"]').value},
                    body: JSON.stringify({[field]: value}),
                });
                const data = await response.json();
                if (!response.ok) throw new Error(data.message || 'No fue posible buscar el préstamo.');
                if (sequence !== searchSequence || input.value.trim() !== value) return;
                const loans = data.loans || [];
                if (form === studentForm) {
                    verifiedRuts.clear();
                    loans.forEach(loan => verifiedRuts.set(loan.id, value));
                }
                showLoans(loans, data.student || null);
            } catch (error) {
                if (sequence === searchSequence && input.value.trim() === value) {
                    feedback.textContent = error.message;
                    showAlert(error.message, form === studentForm ? studentAlert : returnAlert);
                    input.focus();
                }
            }
        });
    };
    bindSearch(studentForm, studentForm.querySelector('[name="rut"]'), 'rut');
    bindSearch(codeForm, codeInput, 'codigo');
    changeStudent.addEventListener('click', () => {
        const studentRut = studentForm.querySelector('[name="rut"]');
        searchSequence++;
        studentRut.value = '';
        verifiedRuts.clear();
        clearSelection();
        results.hidden = true;
        feedback.textContent = '';
        setStudentResult('', '');
        studentRut.focus();
    });
    condition.addEventListener('change', () => {
        const hasIncident = condition.value === 'incidencia';
        root.querySelector('[data-return-incident]').hidden = !hasIncident;
        detail.disabled = !hasIncident || !selectedLoan;
        detail.required = hasIncident && Boolean(selectedLoan);
        detail.setAttribute('aria-required', String(detail.required));
        root.querySelector('[data-return-status]').textContent = hasIncident
            ? 'Con incidencia · fuera de disponibilidad'
            : 'Íntegra y utilizable';
        conditionNote.hidden = !hasIncident || !selectedLoan;
    });
    returnForm.addEventListener('submit', (event) => {
        if (!selectedLoan) {
            event.preventDefault();
            codeInput.focus();
            return;
        }
        if (condition.value === 'incidencia' && !detail.value.trim()) {
            event.preventDefault();
            detail.focus();
        }
    });
})();
</script>
@endpush
