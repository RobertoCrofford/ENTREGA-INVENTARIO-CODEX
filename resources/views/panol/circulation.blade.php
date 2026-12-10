@extends('layouts.app')

@section('title', 'Mostrador · Pañol · Inventario Institucional')

@section('content')
<section class="panol-page panol-circulation-page" data-server-now="{{ $serverNow }}">
    <nav class="panol-breadcrumb" aria-label="Ruta de navegación"><ol><li><a href="{{ route('dashboard') }}">Inventario</a></li><li><a href="{{ route('panoles.index') }}">Pañol</a></li><li aria-current="page">Mostrador</li></ol></nav>
    <header class="panol-heading"><div><span class="panol-eyebrow">{{ $panol->nombre }}</span><h1>Mostrador</h1><p>Registra préstamos y devoluciones por alumno y material.</p></div><div class="panol-heading-actions"><a class="btn btn-outline-primary" href="{{ route('panoles.circulation.history', $panol) }}">Historial</a><a class="btn btn-outline-primary" href="{{ route('panoles.circulation.history', [$panol, 'estado' => 'vencido']) }}">Vencidos</a></div></header>
    <div class="panol-toolbar"><nav class="panol-tabs" aria-label="Secciones de Pañol"><a href="{{ route('panoles.catalog', $panol) }}">Catálogo</a><a href="{{ route('panoles.imports.index', $panol) }}">Carga inicial</a><a href="{{ route('panoles.circulation.index', $panol) }}" aria-current="page">Mostrador</a></nav></div>
    <nav class="panol-operation-modes" aria-label="Tipo de operación"><a href="#student-title" aria-current="page"><i class="bi bi-arrow-up-right-square-fill" aria-hidden="true"></i>Prestar</a><a href="#loans-title"><i class="bi bi-arrow-down-left-square-fill" aria-hidden="true"></i>Devolver</a></nav>
    @if(session('success'))<div class="alert alert-success" role="status">{{ session('success') }}</div>@endif
    @if($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif

    <div class="panol-circulation-grid">
        <div class="panol-circulation-workflow">
            <section class="panol-card panol-circulation-card" aria-labelledby="student-title">
                <header class="panol-card-header"><div><span class="panol-eyebrow">IDENTIFICAR</span><h2 id="student-title">Alumno</h2></div><span class="panol-circulation-meta">Por RUT</span></header>
                <form class="panol-student-lookup" method="POST" action="{{ route('panoles.circulation.students.lookup', $panol) }}" data-local-submit data-lookup-url="{{ route('panoles.circulation.students.lookup', $panol) }}" data-register-url="{{ route('panoles.circulation.students.store', $panol) }}">
                    @csrf
                    <label class="form-label" for="student-rut">RUT del alumno</label>
                    <div class="panol-inline-fields"><input class="form-control" id="student-rut" name="rut" inputmode="text" autocomplete="off" maxlength="20" placeholder="12.345.678-9" required><button class="btn btn-outline-primary" type="submit">Buscar alumno</button></div>
                    <p class="panol-subtle">Escanea o escribe el RUT y presiona Enter.</p>
                    <div class="panol-student-result" data-student-result role="status" aria-live="polite"></div>
                    <div class="panol-student-register" data-student-register hidden>
                        <p>No hay un alumno registrado con ese RUT en este pañol.</p>
                        <label class="form-label" for="student-name">Nombre completo</label><div class="panol-inline-fields"><input class="form-control" id="student-name" name="nombre" maxlength="180" autocomplete="name"><button class="btn btn-outline-primary" type="button" data-register-student>Registrar alumno</button></div>
                    </div>
                    <input type="hidden" name="alumno_id" data-student-id>
                </form>
            </section>

            <section class="panol-card panol-circulation-card" aria-labelledby="material-title">
                <header class="panol-card-header"><div><span class="panol-eyebrow">SELECCIONAR</span><h2 id="material-title">Material</h2></div><span class="panol-circulation-meta">Disponible para préstamo</span></header>
                <form class="panol-material-search" data-local-submit data-material-search><label class="form-label" for="material-query">Código del material</label><div class="panol-inline-fields"><input class="form-control" id="material-query" type="search" autocomplete="off" placeholder="Escanea o escribe el código"><button class="btn btn-outline-primary" type="submit">Agregar material</button></div><p class="panol-subtle">Enter procesa solo el campo activo. La confirmación es independiente.</p></form>
                <div class="visually-hidden" data-material-feedback role="status" aria-live="polite"></div>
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
                    <div class="panol-selected-material" data-selected-material hidden role="status"><strong data-selected-name></strong><span data-selected-detail></span><span class="panol-status" data-selected-count></span><button type="button" class="btn btn-link" data-change-material>Cambiar</button></div>
                </form>
            </section>
        </div>

        <aside class="panol-card panol-circulation-summary" aria-label="Resumen de la operación" data-operation-summary>
            <span class="panol-eyebrow">{{ $panol->nombre }}</span><h2>Resumen · Prestar</h2><dl><div><dt>Alumno</dt><dd data-summary-student>Selecciona un alumno.</dd></div><div><dt>Material seleccionado</dt><dd data-summary-material>Selecciona una unidad o cantidad disponible.</dd></div><div><dt>Devolver hasta</dt><dd data-summary-due>Sin definir</dd></div></dl>
            <label class="form-label" for="due-display">Fecha y hora local de devolución (DD-MM-AAAA HH:mm)</label><input class="form-control" type="text" id="due-display" value="{{ $defaultDue }}" form="checkout-form" inputmode="text" autocomplete="off" placeholder="10-12-2026 18:00" pattern="[0-9]{2}-[0-9]{2}-[0-9]{4} [0-9]{2}:[0-9]{2}" aria-describedby="due-help" required><input type="hidden" id="due-at" name="vence_at" form="checkout-form"><small id="due-help">Hora local de Santiago · formato 24 horas</small><hr><p class="panol-subtle">Revisa los datos antes de confirmar.</p><button class="btn btn-primary panol-circulation-confirm" type="submit" form="checkout-form" disabled data-confirm-loan>Confirmar préstamo</button>
        </aside>
    </div>

    <section class="panol-card panol-circulation-loans" aria-labelledby="loans-title"><div class="panol-card-header"><div><span class="panol-eyebrow">Seguimiento</span><h2 id="loans-title">Préstamos abiertos</h2></div><a href="{{ route('panoles.circulation.history', $panol) }}">Ver historial</a></div>
        @forelse($openLoans as $loan)
            @php($dueLocal = \Carbon\CarbonImmutable::createFromFormat('Y-m-d H:i:s', $loan->vence_at, 'UTC')->setTimezone('America/Santiago'))
            @php($loanOverdue = $dueLocal->lessThanOrEqualTo(\Carbon\CarbonImmutable::parse($serverNow)->setTimezone('America/Santiago')))
            <article class="panol-loan-row"><div><strong>{{ $loan->student->nombre }}</strong><span>{{ $loan->items->map(fn($item) => $item->tipo === 'unidad' ? ($item->unit?->material?->categoria ?? 'Unidad') : ($item->stock?->material?->categoria ?? 'Material').' · '.$item->cantidad.' unidades')->join(' · ') }}</span><small>Devolución {{ $dueLocal->format('d-m-Y H:i') }} · {{ $loanOverdue ? 'Vencido' : 'Pendiente' }}</small></div>
                @can('panol.operar_prestamos', $panol)<form method="POST" action="{{ route('panoles.circulation.returns.store', [$panol, $loan]) }}" class="panol-return-form">@csrf<input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}"><label class="visually-hidden" for="condition-{{ $loan->id }}">Condición de devolución</label><select class="form-select" id="condition-{{ $loan->id }}" name="condicion"><option value="utilizable">Íntegra y utilizable</option><option value="incidencia">Con incidencia</option></select><input class="form-control" name="detalle" maxlength="500" placeholder="Detalle si hay incidencia" aria-label="Detalle de incidencia"><button class="btn btn-outline-primary" type="submit">Registrar devolución</button></form>@endcan
            </article>
        @empty <div class="panol-empty">No hay préstamos abiertos.</div>@endforelse
    </section>

    @if($canResolveIncidents)<section class="panol-card panol-circulation-incidents" aria-labelledby="incidents-title"><div class="panol-card-header"><div><span class="panol-eyebrow">Disponibilidad retenida</span><h2 id="incidents-title">Incidencias por resolver</h2></div></div>
        @forelse($incidents as $incident)<article class="panol-loan-row"><div><strong>{{ $incident->item->loan->student->nombre }} · {{ $incident->item->material_snapshot }}</strong><span>{{ $incident->detalle }}</span></div><form method="POST" action="{{ route('panoles.circulation.incidents.resolve', [$panol, $incident]) }}">@csrf<label class="visually-hidden" for="resolve-{{ $incident->id }}">Resolución</label><input class="form-control" id="resolve-{{ $incident->id }}" name="resolucion" maxlength="500" placeholder="Acción verificada" required><label><input type="checkbox" name="confirma_utilizable" value="1" required> Confirmo que está utilizable</label><button class="btn btn-outline-primary" type="submit">Liberar material</button></form></article>
        @empty <div class="panol-empty">No hay incidencias pendientes.</div>@endforelse
    </section>@endif
</section>
@endsection

@push('scripts')
<script>
(() => {
    const root = document.querySelector('.panol-circulation-page');
    const lookup = root?.querySelector('.panol-student-lookup');
    if (!lookup) return;
    const rut = lookup.querySelector('[name="rut"]');
    const registerPanel = lookup.querySelector('[data-student-register]');
    const result = lookup.querySelector('[data-student-result]');
    const studentId = lookup.querySelector('[data-student-id]');
    const checkoutStudent = root.querySelector('[data-checkout-student-id]');
    const confirm = root.querySelector('[data-confirm-loan]');
    const summaryStudent = root.querySelector('[data-summary-student]');
    const materialSearch = root.querySelector('[data-material-search]');
    const materialQuery = root.querySelector('#material-query');
    const materialFeedback = root.querySelector('[data-material-feedback]');
    let selectedStudent = null;
    let requestSequence = 0;
    let requestedRut = '';
    const invalidateStudent = () => {
        selectedStudent = null;
        studentId.value = '';
        checkoutStudent.value = '';
        confirm.disabled = true;
        summaryStudent.textContent = 'Selecciona un alumno para comenzar.';
        materialSearch.querySelectorAll('input, button').forEach((control) => { control.disabled = false; });
    };
    const request = async (url, body) => {
        const response = await fetch(url, {method: 'POST', headers: {'Accept':'application/json','Content-Type':'application/json','X-CSRF-TOKEN':lookup.querySelector('[name="_token"]').value}, body: JSON.stringify(body)});
        const data = await response.json();
        if (!response.ok) throw new Error(data.message || 'No fue posible completar la acción.');
        return data;
    };
    const setStudent = (data) => {
        selectedStudent = data.student;
        studentId.value = selectedStudent.id;
        checkoutStudent.value = selectedStudent.id;
        result.innerHTML = '';
        const name = document.createElement('strong'); name.textContent = selectedStudent.name;
        const normalizedRut = selectedStudent.rut || '';
        const body = normalizedRut.slice(0, -1);
        const formattedRut = body ? `${body.replace(/\B(?=(\d{3})+(?!\d))/g, '.')}-${normalizedRut.slice(-1)}` : normalizedRut;
        const identifier = document.createElement('small'); identifier.textContent = `RUT ${formattedRut}${data.overdue ? ' · Tiene material vencido pendiente en este pañol.' : ''}`;
        result.append(name, identifier);
        result.classList.toggle('is-warning', Boolean(data.overdue));
        registerPanel.hidden = true;
        summaryStudent.textContent = selectedStudent.name;
        confirm.disabled = Boolean(data.overdue) || !root.querySelector('[data-material-options] input:checked');
        materialSearch.querySelectorAll('input, button').forEach((control) => { control.disabled = Boolean(data.overdue); });
        materialQuery.focus();
    };
    rut.addEventListener('input', () => {
        if (rut.value !== requestedRut) {
            requestSequence++;
            invalidateStudent();
            registerPanel.hidden = true;
            result.textContent = 'Busca de nuevo para confirmar que el alumno corresponde al RUT ingresado.';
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
            else { selectedStudent = null; checkoutStudent.value = ''; result.textContent = 'No encontramos este alumno en el padrón del pañol.'; registerPanel.hidden = false; registerPanel.querySelector('[name="nombre"]').focus(); }
        } catch (error) { if (thisRequest === requestSequence && requestedRut === rut.value) { result.textContent = error.message; registerPanel.hidden = true; rut.focus(); } }
    });
    lookup.querySelector('[data-register-student]').addEventListener('click', async () => {
        const thisRequest = ++requestSequence;
        const submittedRut = rut.value;
        invalidateStudent();
        try { const data = await request(lookup.dataset.registerUrl, {rut: submittedRut, nombre: registerPanel.querySelector('[name="nombre"]').value}); if (thisRequest === requestSequence && submittedRut === rut.value) setStudent(data); }
        catch (error) { if (thisRequest === requestSequence && submittedRut === rut.value) { result.textContent = error.message; rut.focus(); } }
    });
    lookup.querySelector('#student-name').addEventListener('keydown', (event) => { if (event.key === 'Enter') event.preventDefault(); });
    const options = [...root.querySelectorAll('[data-material-option]')];
    const selectedMaterialCard = root.querySelector('[data-selected-material]');
    let materialCommitted = false;
    const updateSelection = () => {
        const chosen = root.querySelector('[data-material-options] input:checked');
        const due = root.querySelector('#due-display');
        const selectedQuantity = root.querySelector('[data-selected-quantity]');
        const selectedId = root.querySelector('[data-selected-item-id]');
        selectedId.value = materialCommitted ? (chosen?.dataset.id || '') : '';
        selectedQuantity.value = chosen?.dataset.kind === 'saldo' ? (chosen.closest('[data-material-option]').querySelector('[data-quantity]').value || '1') : '1';
        confirm.disabled = !selectedStudent || !materialCommitted || Boolean(result.classList.contains('is-warning'));
        const quantity = Number(selectedQuantity.value || 1);
        const quantityLabel = `${quantity} ${quantity === 1 ? 'unidad' : 'unidades'}`;
        root.querySelector('[data-summary-material]').textContent = materialCommitted && chosen ? `${chosen.dataset.label} · ${quantityLabel}` : 'Selecciona una unidad o cantidad disponible.';
        root.querySelector('[data-summary-due]').textContent = due.value ? due.value.replace(' ', ' · ') + ' (hora local)' : 'Sin definir';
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
        materialCommitted = true;
        selectedMaterialCard.hidden = false;
        root.querySelector('[data-material-options]').hidden = true;
        options.forEach((option) => { option.hidden = true; });
        updateSelection();
        materialFeedback.textContent = 'Material seleccionado. La confirmación permanece separada.';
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
            materialQuery.value = '';
            materialQuery.focus();
            return;
        }
        options.forEach(option => { option.hidden = term === '' || !option.dataset.search.includes(term); });
        const matching = options.filter(option => !option.hidden);
        root.querySelector('[data-material-options]').hidden = matching.length === 0;
        const firstVisible = options.find(option => !option.hidden);
        if (firstVisible) {
            if (matching.length === 1) {
                firstVisible.querySelector('input[type="radio"]').checked = true;
                updateSelection();
                if (firstVisible.dataset.code && firstVisible.dataset.code === term) {
                    commitMaterial();
                } else {
                    firstVisible.querySelector('input[type="radio"]').focus();
                }
            } else {
                firstVisible.querySelector('input[type="radio"]').focus();
            }
        } else {
            materialQuery.focus();
        }
    });
    root.querySelector('[data-material-options]').addEventListener('change', () => {
        if (!materialCommitted) commitMaterial();
        else updateSelection();
    });
    root.querySelector('[data-change-material]').addEventListener('click', () => {
        materialCommitted = false;
        selectedMaterialCard.hidden = true;
        materialQuery.value = '';
        root.querySelector('[data-material-options]').hidden = true;
        const selected = root.querySelector('[data-material-options] input:checked');
        if (selected) selected.checked = false;
        options.forEach(option => { option.hidden = true; });
        materialFeedback.textContent = '';
        materialQuery.focus();
        updateSelection();
    });
    root.querySelector('#due-display').addEventListener('change', updateSelection);
    root.querySelectorAll('[data-quantity]').forEach(input => input.addEventListener('change', updateSelection));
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
@endpush
