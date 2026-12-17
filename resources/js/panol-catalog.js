import { Modal } from 'bootstrap';

const page = document.querySelector('[data-catalog-page]');
if (page) {
    page.querySelectorAll('.panol-catalog-modal').forEach((modalElement) => {
        if (modalElement.parentElement !== document.body) document.body.append(modalElement);
    });
    page.dataset.enhanced = 'true';

    const canManage = page.dataset.canManage === 'true';
    const searchUrl = page.dataset.searchUrl;
    const previewUrl = page.dataset.previewUrl;
    const exportUrl = page.dataset.exportUrl;
    const filterForm = document.querySelector('#catalog-filter-form');
    const searchInput = document.querySelector('#buscar-material');
    const locationFilter = document.querySelector('#ubicacion');
    const stateFilter = document.querySelector('#estado');
    const rowsHost = document.querySelector('[data-catalog-rows]');
    const tableWrap = document.querySelector('[data-catalog-table-wrap]');
    const emptyState = document.querySelector('[data-catalog-empty]');
    const pagination = document.querySelector('[data-catalog-pagination]');
    const feedback = document.querySelector('[data-catalog-feedback]');
    const resultSummary = document.querySelector('[data-catalog-result-summary]');
    const filterToggle = document.querySelector('[data-filter-toggle]');
    const filterPanel = document.querySelector('#catalog-filter-panel');
    const exportLink = document.querySelector('[data-catalog-export]');
    const selected = new Map();
    let currentPage = 1;
    let requestSequence = 0;
    let requestController = null;
    let searchTimer = null;
    let operation = null;
    let focusReturn = null;

    const detailModalElement = document.querySelector('#catalog-detail-modal');
    const detailModal = detailModalElement ? Modal.getOrCreateInstance(detailModalElement) : null;
    const operationModalElement = document.querySelector('#catalog-operation-modal');
    const operationModal = operationModalElement ? Modal.getOrCreateInstance(operationModalElement) : null;
    const operationForm = document.querySelector('[data-operation-form]');
    const operationFields = document.querySelector('[data-operation-fields]');
    const operationScope = document.querySelector('[data-operation-scope]');
    const operationError = document.querySelector('[data-operation-error]');
    const operationSuccess = document.querySelector('[data-operation-success]');
    const operationReason = document.querySelector('[data-operation-reason]');
    const operationReasonField = document.querySelector('[data-operation-reason-field]');
    const operationPreviewButton = document.querySelector('[data-operation-preview]');
    const operationConfirmButton = document.querySelector('[data-operation-confirm]');

    const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (char) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;',
    })[char]);
    const formatNumber = (value) => new Intl.NumberFormat('es-CL').format(Number(value || 0));
    const activeFilters = () => ({ q: searchInput?.value?.trim() || '', ubicacion: locationFilter?.value || '', estado: stateFilter?.value || '' });
    const requestUrl = (pageNumber = currentPage) => {
        const url = new URL(searchUrl, window.location.origin);
        const filters = activeFilters();
        Object.entries(filters).forEach(([key, value]) => value && url.searchParams.set(key, value));
        url.searchParams.set('page', String(pageNumber));
        return url;
    };

    const updateExportUrl = () => {
        if (!exportLink) return;
        const url = new URL(exportUrl, window.location.origin);
        Object.entries(activeFilters()).forEach(([key, value]) => value && url.searchParams.set(key, value));
        exportLink.href = url.toString();
    };

    const filterBadge = document.querySelector('[data-active-filter-count]');
    const updateFilterBadge = () => {
        const count = [locationFilter?.value, stateFilter?.value].filter(Boolean).length;
        if (filterBadge) { filterBadge.hidden = count === 0; filterBadge.textContent = String(count); }
        const clear = document.querySelector('[data-filter-clear]');
        if (clear) clear.hidden = !count && !searchInput?.value?.trim();
    };

    const showFeedback = (message, kind = 'info') => {
        if (!feedback) return;
        feedback.hidden = !message;
        feedback.className = `panol-catalog-feedback ${kind ? `is-${kind}` : ''}`;
        feedback.textContent = message || '';
    };

    const makeCell = (className, content) => {
        const cell = document.createElement('td');
        if (className) cell.className = className;
        if (content instanceof Node) cell.append(content);
        else cell.textContent = content ?? '';
        return cell;
    };

    const detailButton = (row) => {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn btn-outline-primary panol-row-detail';
        button.dataset.rowDetail = '';
        button.textContent = 'Ver detalle';
        button.setAttribute('aria-label', `Ver detalle de ${row.material}`);
        Object.entries({
            material: row.material, description: row.detalle_material, type: row.tipo,
            location: row.ubicacion, status: row.estado, statusDetail: row.estado_detalle,
            quantity: row.cantidad, available: row.cantidad_disponible, code: row.codigo,
            serial: row.serial, custody: row.custodia_pendiente ? '1' : '0', comment: row.detalle,
            category: row.categoria, brand: row.marca, model: row.modelo, locationId: row.ubicacion_id,
        }).forEach(([key, value]) => { button.dataset[key] = value ?? ''; });
        return button;
    };

    const rowActionMenu = (row) => {
        const wrapper = document.createElement('div');
        wrapper.className = 'dropdown panol-row-menu';
        wrapper.innerHTML = `<button class="btn btn-outline-primary" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Acciones para ${escapeHtml(row.material)}"><i class="bi bi-three-dots" aria-hidden="true"></i></button>
            <ul class="dropdown-menu dropdown-menu-end">
                <li><button class="dropdown-item" type="button" data-row-edit>Editar</button></li>
                <li><button class="dropdown-item" type="button" data-row-rename>Renombrar ficha compartida</button></li>
                ${row.target_type === 'saldo' ? '<li><button class="dropdown-item" type="button" data-row-adjust>Ajustar cantidad</button></li>' : ''}
                <li><button class="dropdown-item text-danger" type="button" data-row-retire>Dar de baja</button></li>
            </ul>`;
        return wrapper;
    };

    const renderRow = (row) => {
        const tr = document.createElement('tr');
        tr.dataset.catalogRow = '';
        tr.dataset.targetType = row.target_type;
        tr.dataset.targetId = row.target_id;
        if (canManage) {
            const checkbox = document.createElement('input');
            checkbox.className = 'form-check-input';
            checkbox.type = 'checkbox';
            checkbox.dataset.rowSelect = '';
            checkbox.setAttribute('aria-label', `Seleccionar ${row.material} en ${row.ubicacion}`);
            checkbox.checked = selected.has(`${row.target_type}:${row.target_id}`);
            tr.append(makeCell('panol-select-col', checkbox));
        }

        const material = document.createElement('div');
        material.className = 'panol-catalog-material';
        const title = document.createElement('strong');
        title.className = 'panol-material-name';
        title.textContent = row.material;
        const subtitle = document.createElement('span');
        subtitle.className = 'panol-subtle';
        const details = [row.marca, row.modelo, row.tipo]
            .filter((value, index, values) => value && values.indexOf(value) === index);
        subtitle.textContent = `${details.join(' · ')}${row.custodia_pendiente ? `${details.length ? ' · ' : ''}Custodia pendiente` : ''}`;
        const mobileLocation = document.createElement('span');
        mobileLocation.className = 'panol-mobile-location';
        mobileLocation.textContent = ` · ${row.ubicacion}`;
        subtitle.append(mobileLocation);
        material.append(title, subtitle);
        tr.append(makeCell('panol-catalog-material-col', material));
        tr.append(makeCell('panol-location-col', row.ubicacion));

        const status = document.createElement('span');
        status.className = 'panol-status';
        status.textContent = row.estado;
        tr.append(makeCell('panol-state-col', status));

        const quantity = document.createElement('span');
        const quantityValue = document.createElement('strong');
        quantityValue.textContent = formatNumber(row.cantidad);
        const quantityUnit = document.createElement('span');
        quantityUnit.className = 'panol-quantity-label';
        quantityUnit.textContent = Number(row.cantidad) === 1 ? 'unidad' : 'unidades';
        quantity.append(quantityValue, ' ', quantityUnit);
        tr.append(makeCell('panol-quantity-col', quantity));
        const code = document.createElement('span');
        code.textContent = row.codigo || '—';
        tr.append(makeCell('panol-code-col', code));

        const actions = document.createElement('div');
        actions.className = 'panol-catalog-actions';
        actions.append(detailButton(row));
        if (canManage) actions.append(rowActionMenu(row));
        tr.append(makeCell('panol-catalog-row-actions', actions));
        return tr;
    };

    const renderPagination = (meta) => {
        if (!pagination) return;
        pagination.replaceChildren();
        pagination.hidden = meta.last_page <= 1;
        if (meta.last_page <= 1) return;
        const summary = document.createElement('span');
        summary.className = 'panol-pagination-summary';
        summary.textContent = `${formatNumber(meta.from)}–${formatNumber(meta.to)} de ${formatNumber(meta.total)}`;
        const controls = document.createElement('div');
        controls.className = 'panol-pagination-controls';
        const addButton = (label, number, disabled, ariaLabel) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'btn btn-outline-primary';
            button.textContent = label;
            button.disabled = disabled;
            button.dataset.catalogPageNumber = number;
            button.setAttribute('aria-label', ariaLabel);
            controls.append(button);
        };
        addButton('Anterior', meta.current_page - 1, meta.current_page <= 1, 'Página anterior');
        const current = document.createElement('span');
        current.setAttribute('aria-current', 'page');
        current.textContent = `Página ${meta.current_page} de ${meta.last_page}`;
        controls.append(current);
        addButton('Siguiente', meta.current_page + 1, meta.current_page >= meta.last_page, 'Página siguiente');
        pagination.append(summary, controls);
    };

    const renderRows = (data) => {
        if (!rowsHost) return;
        rowsHost.replaceChildren(...data.rows.map(renderRow));
        const hasRows = data.rows.length > 0;
        if (tableWrap) tableWrap.hidden = !hasRows;
        if (emptyState) emptyState.hidden = hasRows;
        if (resultSummary) {
            const filters = activeFilters();
            const label = filters.ubicacion ? locationFilter?.selectedOptions[0]?.textContent : 'todas las ubicaciones';
            resultSummary.textContent = `${formatNumber(data.pagination.total)} resultados · ${label || 'todas las ubicaciones'}`;
        }
        renderPagination(data.pagination);
        syncSelectAll();
        updateExportUrl();
        updateSelectionToolbar();
    };

    const loadPage = async (number = 1, { quiet = false } = {}) => {
        const sequence = ++requestSequence;
        requestController?.abort();
        requestController = new AbortController();
        currentPage = Math.max(1, number);
        updateExportUrl();
        if (!quiet) showFeedback('Actualizando catálogo…', 'loading');
        try {
            const response = await fetch(requestUrl(currentPage), {
                credentials: 'same-origin', signal: requestController.signal,
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            if (!response.ok) throw new Error(response.status === 403 ? 'No tienes permiso para consultar este pañol.' : 'No fue posible actualizar el catálogo. Reintenta.');
            const data = await response.json();
            if (sequence !== requestSequence) return;
            renderRows(data);
            showFeedback('', '');
        } catch (error) {
            if (error.name === 'AbortError' || sequence !== requestSequence) return;
            showFeedback(error.message || 'No fue posible actualizar el catálogo. Reintenta.', 'error');
        }
    };

    const invalidatePendingSearch = () => {
        requestSequence += 1;
        requestController?.abort();
        requestController = null;
    };

    const updateSelectionToolbar = () => {
        const toolbar = document.querySelector('[data-selection-toolbar]');
        if (!toolbar) return;
        toolbar.hidden = selected.size === 0;
        toolbar.querySelector('[data-selection-count]').textContent = String(selected.size);
    };

    const clearSelection = () => {
        selected.clear();
        page.querySelectorAll('[data-row-select]').forEach((checkbox) => { checkbox.checked = false; });
        const selectAll = page.querySelector('[data-select-all]');
        if (selectAll) { selectAll.checked = false; selectAll.indeterminate = false; }
        updateSelectionToolbar();
    };

    const syncSelectAll = () => {
        const selectAll = page.querySelector('[data-select-all]');
        const rows = [...page.querySelectorAll('[data-row-select]')];
        if (!selectAll) return;
        const checked = rows.filter((checkbox) => checkbox.checked).length;
        selectAll.checked = rows.length > 0 && checked === rows.length;
        selectAll.indeterminate = checked > 0 && checked < rows.length;
    };

    const targetsFromSelection = () => [...selected.values()];
    const openDetail = (button) => {
        focusReturn = button;
        document.querySelector('[data-detail-title]').textContent = button.dataset.material || 'Detalle del material';
        document.querySelector('[data-detail-description]').textContent = button.dataset.description || '';
        const fields = document.querySelector('[data-detail-fields]');
        fields.replaceChildren();
        const entries = [
            ['Tipo', button.dataset.type], ['Ubicación', button.dataset.location], ['Estado', button.dataset.statusDetail || button.dataset.status],
            ['Cantidad', button.dataset.quantity], ['Disponibilidad', `${button.dataset.available || 0} de ${button.dataset.quantity || 0} disponibles`],
            ['Código instituto', button.dataset.code || '—'], ['Serial', button.dataset.serial || '—'],
            ['Custodia', button.dataset.custody === '1' ? 'Pendiente de resolver' : 'Sin vínculo pendiente'], ['Observación', button.dataset.comment || '—'],
        ];
        entries.forEach(([label, value]) => {
            const wrapper = document.createElement('div');
            const dt = document.createElement('dt'); dt.textContent = label;
            const dd = document.createElement('dd'); dd.textContent = value || '—';
            wrapper.append(dt, dd); fields.append(wrapper);
        });
        detailModal?.show();
    };

    const fieldDefinitions = (row, action, multiple) => {
        if (action === 'renombrar') return [['nombre_visible', 'Nombre visible', 'text', row?.material || '', true]];
        if (action === 'ajustar_cantidad') return [
            ['delta', 'Diferencia de cantidad (+ aumenta, − reduce)', 'number', '', true],
            ['estado_material', 'Estado del material que se ajusta', 'select', row?.estado && row.estado !== 'Varios estados' ? row.estado : '', true],
        ];
        const fields = [
            ['nombre_visible', 'Nombre visible', 'text', row?.material || '', false],
            ['categoria', 'Categoría', 'text', row?.categoria || '', false],
            ['marca', 'Marca', 'text', row?.marca || '', false],
            ['modelo', 'Modelo', 'text', row?.modelo || '', false],
            ['ubicacion_id', 'Ubicación', 'select-location', row?.ubicacion_id || '', false],
        ];
        if (!multiple && row?.target_type === 'unidad') {
            fields.push(
                ['codigo_instituto', 'Código instituto', 'text', row.codigo || '', false],
                ['serial', 'Serial', 'text', row.serial || '', false],
                ['estado_material', 'Estado', 'select-state', row.estado || '', false],
                ['comentario', 'Observación', 'text', row.detalle || '', false],
            );
        }
        return fields;
    };

    const createField = ([name, label, kind, value, required], index, action) => {
        const wrapper = document.createElement('div');
        wrapper.className = 'panol-operation-field';
        const applyLabel = document.createElement('label');
        applyLabel.className = 'panol-operation-apply';
        const apply = document.createElement('input');
        apply.type = 'checkbox'; apply.dataset.applyField = name; apply.checked = required;
        applyLabel.append(apply, document.createTextNode(action === 'ajustar_cantidad' ? 'Completar' : 'Aplicar'));
        const controlLabel = document.createElement('label');
        const id = `catalog-field-${index}`;
        controlLabel.className = 'form-label'; controlLabel.htmlFor = id; controlLabel.textContent = label;
        let control;
        if (kind.startsWith('select')) {
            control = document.createElement('select');
            control.className = 'form-select';
            const options = kind === 'select-location' ? [...locationFilter.options].filter((option) => option.value) : kind === 'select-state' ? [...stateFilter.options].filter((option) => option.value) : [...stateFilter.options].filter((option) => option.value);
            control.add(new Option(kind === 'select-location' ? 'Selecciona una ubicación' : 'Selecciona un estado', ''));
            options.forEach((option) => control.add(new Option(option.textContent, option.value)));
        } else {
            control = document.createElement(kind === 'number' ? 'input' : 'input');
            control.type = kind;
            if (kind === 'number') { control.step = '1'; control.inputMode = 'numeric'; }
            control.maxLength = name === 'comentario' ? 10000 : 180;
        }
        control.id = id; control.name = name; control.value = value ?? '';
        control.disabled = !apply.checked;
        apply.addEventListener('change', () => { control.disabled = !apply.checked; if (apply.checked) control.focus(); });
        wrapper.append(applyLabel, controlLabel, control);
        return wrapper;
    };

    const resetOperationState = () => {
        operationModalElement?.classList.remove('is-previewing');
        operationScope.hidden = true; operationScope.replaceChildren();
        operationError.hidden = true; operationError.textContent = '';
        operationSuccess.hidden = true; operationSuccess.textContent = '';
        operationConfirmButton.hidden = true;
        operationPreviewButton.hidden = false;
        operationPreviewButton.disabled = false;
        operationFields.hidden = false;
        operationReasonField.hidden = false;
        document.querySelector('[data-operation-description]').hidden = false;
    };

    const openOperation = (action, targets, sourceButton, row = null) => {
        if (!operationModal || !targets.length) return;
        document.querySelector('[data-operation-close]').textContent = 'Cancelar';
        focusReturn = sourceButton?.closest('.dropdown')?.querySelector('[data-bs-toggle="dropdown"]') || sourceButton;
        operation = { action, targets, confirmUrl: null };
        resetOperationState();
        const multiple = targets.length > 1;
        const titles = { editar: multiple ? 'Editar selección' : 'Editar material', renombrar: 'Renombrar ficha compartida', ajustar_cantidad: 'Ajustar cantidad', dar_baja: 'Dar de baja material' };
        document.querySelector('[data-operation-title]').textContent = titles[action];
        document.querySelector('[data-operation-description]').textContent = action === 'dar_baja'
            ? 'Se revisarán préstamos, incidencias y cantidades comprometidas antes de confirmar la baja lógica.'
            : action === 'renombrar'
                ? 'El nombre visible se comparte con las existencias y unidades vinculadas. Revisa el alcance antes de confirmar.'
                : multiple
                    ? 'Solo se muestran campos compatibles con todas las filas seleccionadas. La vista previa mostrará fichas compartidas y alcance.'
                    : 'Los campos no marcados quedan sin cambios. La vista previa comprobará conflictos y disponibilidad.';
        operationFields.replaceChildren();
        fieldDefinitions(row, action, multiple).forEach((field, index) => operationFields.append(createField(field, index, action)));
        operationReason.value = '';
        operationFields.hidden = action === 'dar_baja';
        operationReasonField.hidden = false;
        operationModal.show();
        window.setTimeout(() => (operationFields.querySelector('input:not(:disabled), select:not(:disabled)') || operationReason)?.focus({ preventScroll: true }), 40);
    };

    const operationChanges = () => {
        const changes = {};
        if (operation.action === 'dar_baja') return changes;
        operationFields.querySelectorAll('[data-apply-field]:checked').forEach((checkbox) => {
            const control = operationFields.querySelector(`[name="${CSS.escape(checkbox.dataset.applyField)}"]`);
            if (control) changes[control.name] = control.value;
        });
        return changes;
    };

    const renderScope = (scope, status, reason = operationReason?.value?.trim() || '') => {
        operationScope.replaceChildren();
        operationScope.hidden = false;
        const title = document.createElement('h3');
        const isPreview = status === 'previewed' || status === 'confirmed';
        title.textContent = status === 'blocked' ? 'No se puede confirmar' : status === 'needs_review' ? 'La vista previa quedó desactualizada' : isPreview ? 'Antes → después' : 'Alcance de la operación';
        operationScope.append(title);
        const blockers = Array.isArray(scope?.blockers) ? scope.blockers : [];
        const materials = Array.isArray(scope?.fichas_compartidas) ? scope.fichas_compartidas : [];
        const items = Array.isArray(scope?.items) ? scope.items : [];
        const list = document.createElement('ul');
        list.className = 'panol-operation-diff-list';
        if (operation?.action === 'renombrar' || operation?.action === 'editar') {
            [...materials].reverse().forEach((material) => {
                const before = material.before || {};
                const after = material.after || {};
                const beforeName = before.nombre_visible || before.categoria || material.nombre || 'Material';
                const afterName = after.nombre_visible || after.categoria || beforeName;
                const li = document.createElement('li');
                li.textContent = `${beforeName} → ${afterName}`;
                list.append(li);
            });
        } else {
            items.slice(0, 12).forEach((item) => {
                const before = item.before || {};
                const after = item.after || {};
                const labelFor = (snapshot) => {
                    const name = snapshot.material?.nombre_visible || snapshot.material?.categoria || item.nombre || 'Material';
                    const quantity = snapshot.cantidad ?? item.cantidad ?? 1;
                    const unit = Number(quantity) === 1 ? 'unidad' : 'unidades';
                    return `${name} · ${snapshot.ubicacion || item.ubicacion || 'ubicación actual'} · ${formatNumber(quantity)} ${unit}`;
                };
                const li = document.createElement('li');
                li.textContent = operation?.action === 'dar_baja' ? `${labelFor(before)} → Baja lógica` : `${labelFor(before)} → ${labelFor(after)}`;
                list.append(li);
            });
        }
        if (list.childElementCount) operationScope.append(list);
        const counts = items.reduce((result, item) => {
            result[item.type] = (result[item.type] || 0) + 1;
            return result;
        }, {});
        const affectedUnits = materials.reduce((total, material) => total + Number(material.unidades_afectadas || 0), 0);
        const affectedStocks = materials.reduce((total, material) => total + Number(material.saldos_afectados || 0), 0);
        const summary = document.createElement('p');
        summary.className = 'panol-operation-summary';
        summary.textContent = operation?.action === 'renombrar' || operation?.action === 'editar'
            ? `${Number(scope?.cantidad_fichas_compartidas || materials.length)} fichas compartidas · revisa su alcance antes de guardar.`
            : `${Number(scope?.cantidad_objetivos || items.length)} filas · ${affectedUnits || counts.unidad || 0} unidades identificadas · ${affectedStocks || counts.saldo || 0} saldos agrupados`;
        if (isPreview && reason && (operation?.action === 'renombrar' || operation?.action === 'editar')) {
            const reasonDetails = document.createElement('details');
            reasonDetails.className = 'panol-operation-reason-details';
            const reasonSummary = document.createElement('summary');
            reasonSummary.textContent = summary.textContent;
            reasonSummary.setAttribute('aria-label', `${summary.textContent} Ver motivo`);
            reasonDetails.append(reasonSummary);
            const reasonLine = document.createElement('p');
            reasonLine.className = 'panol-operation-reason';
            reasonLine.textContent = `Motivo: ${reason}`;
            reasonDetails.append(reasonLine);
            operationScope.append(reasonDetails);
        } else {
            operationScope.append(summary);
        }
        if (isPreview && reason && operation?.action !== 'renombrar' && operation?.action !== 'editar') {
            const reasonLine = document.createElement('p');
            reasonLine.className = 'panol-operation-reason';
            reasonLine.textContent = `Motivo: ${reason}`;
            operationScope.append(reasonLine);
        }
        if (isPreview && status !== 'confirmed') {
            const warning = document.createElement('p');
            warning.className = 'panol-operation-warning';
            warning.textContent = 'Si un registro cambia durante la revisión, el lote se rechaza completo.';
            operationScope.append(warning);
        }
        if (blockers.length) {
            const blockerTitle = document.createElement('strong'); blockerTitle.textContent = 'Requiere revisión:'; operationScope.append(blockerTitle);
            const blockerList = document.createElement('ul');
            blockers.forEach((blocker) => { const li = document.createElement('li'); li.textContent = blocker.message || 'La operación requiere revisión.'; blockerList.append(li); });
            operationScope.append(blockerList);
        }
    };

    const postJson = async (url, body) => {
        const response = await fetch(url, {
            method: 'POST', credentials: 'same-origin',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '', 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify(body),
        });
        const data = await response.json().catch(() => ({}));
        if (!response.ok && response.status !== 409) throw new Error(data.message || 'No fue posible guardar la operación.');
        return { response, data };
    };

    filterForm?.addEventListener('submit', (event) => { event.preventDefault(); clearSelection(); loadPage(1); });
    filterForm?.addEventListener('reset', (event) => {
        event.preventDefault();
        if (searchInput) searchInput.value = '';
        if (locationFilter) locationFilter.value = '';
        if (stateFilter) stateFilter.value = '';
        clearSelection();
        loadPage(1);
    });
    searchInput?.addEventListener('input', () => {
        window.clearTimeout(searchTimer);
        invalidatePendingSearch();
        clearSelection();
        updateExportUrl();
        searchTimer = window.setTimeout(() => loadPage(1, { quiet: true }), 180);
    });
    [locationFilter, stateFilter].forEach((control) => control?.addEventListener('change', () => {
        window.clearTimeout(searchTimer);
        clearSelection();
        updateFilterBadge();
        updateExportUrl();
        loadPage(1, { quiet: true });
    }));
    filterToggle?.addEventListener('click', () => {
        const expanded = filterToggle.getAttribute('aria-expanded') === 'true';
        filterToggle.setAttribute('aria-expanded', String(!expanded));
        filterPanel?.classList.toggle('is-mobile-open', !expanded);
        if (!expanded) filterPanel?.querySelector('select')?.focus();
    });
    filterPanel?.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape' || !filterPanel.classList.contains('is-mobile-open')) return;
        event.preventDefault();
        filterPanel.classList.remove('is-mobile-open');
        filterToggle?.setAttribute('aria-expanded', 'false');
        filterToggle?.focus();
    });
    page.addEventListener('click', (event) => {
        const detail = event.target.closest('[data-row-detail]');
        if (detail) { openDetail(detail); return; }
        const pageButton = event.target.closest('[data-catalog-page-number]');
        if (pageButton && !pageButton.disabled) { loadPage(Number(pageButton.dataset.catalogPageNumber)); return; }
        if (!canManage) return;
        const row = event.target.closest('[data-catalog-row]');
        if (!row) return;
        const target = { type: row.dataset.targetType, id: Number(row.dataset.targetId) };
        const checked = event.target.closest('[data-row-edit]');
        if (checked) { openOperation('editar', [target], checked, rowToObject(row)); return; }
        const rename = event.target.closest('[data-row-rename]');
        if (rename) { openOperation('renombrar', [target], rename, rowToObject(row)); return; }
        const adjust = event.target.closest('[data-row-adjust]');
        if (adjust) { openOperation('ajustar_cantidad', [target], adjust, rowToObject(row)); return; }
        const retire = event.target.closest('[data-row-retire]');
        if (retire) { openOperation('dar_baja', [target], retire, rowToObject(row)); }
    });

    function rowToObject(row) {
        const detail = row.querySelector('[data-row-detail]')?.dataset || {};
        return {
            target_type: row.dataset.targetType, target_id: Number(row.dataset.targetId),
            material: detail.material, detalle_material: detail.description, tipo: detail.type,
            ubicacion: detail.location, estado: detail.status, estado_detalle: detail.statusDetail,
            cantidad: detail.quantity, cantidad_disponible: detail.available, codigo: detail.code,
            serial: detail.serial, custodia_pendiente: detail.custody === '1', detalle: detail.comment,
            categoria: detail.category || '', marca: detail.brand || '', modelo: detail.model || '', ubicacion_id: detail.locationId || '',
        };
    }

    page.addEventListener('change', (event) => {
        const checkbox = event.target.closest('[data-row-select]');
        if (checkbox) {
            const row = checkbox.closest('[data-catalog-row]');
            const key = `${row.dataset.targetType}:${row.dataset.targetId}`;
            if (checkbox.checked) selected.set(key, { type: row.dataset.targetType, id: Number(row.dataset.targetId) });
            else selected.delete(key);
            syncSelectAll();
            updateSelectionToolbar();
        }
    });

    page.querySelector('[data-select-all]')?.addEventListener('change', (event) => {
        const checked = event.currentTarget.checked;
        page.querySelectorAll('[data-row-select]').forEach((checkbox) => {
            checkbox.checked = checked;
            const row = checkbox.closest('[data-catalog-row]');
            const key = `${row.dataset.targetType}:${row.dataset.targetId}`;
            if (checked) selected.set(key, { type: row.dataset.targetType, id: Number(row.dataset.targetId) });
            else selected.delete(key);
        });
        syncSelectAll();
        updateSelectionToolbar();
    });

    document.querySelector('[data-selection-clear]')?.addEventListener('click', clearSelection);
    document.querySelector('[data-bulk-edit]')?.addEventListener('click', (event) => openOperation('editar', targetsFromSelection(), event.currentTarget, null));
    document.querySelector('[data-bulk-retire]')?.addEventListener('click', (event) => openOperation('dar_baja', targetsFromSelection(), event.currentTarget, null));

    detailModalElement?.addEventListener('hidden.bs.modal', () => { if (focusReturn?.isConnected) focusReturn.focus(); });
    operationModalElement?.addEventListener('shown.bs.modal', () => page.classList.add('panol-operation-open'));
    operationModalElement?.addEventListener('hidden.bs.modal', () => {
        page.classList.remove('panol-operation-open');
        operationModalElement.classList.remove('is-previewing');
        if (focusReturn?.isConnected) focusReturn.focus();
    });

    operationForm?.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (!operation) return;
        resetOperationState();
        if (!operationReason.value.trim()) {
            operationError.textContent = 'Escribe el motivo para previsualizar esta operación.'; operationError.hidden = false; operationReason.focus(); return;
        }
        const changes = operationChanges();
        if (operation.action !== 'dar_baja' && Object.keys(changes).length === 0) {
            operationError.textContent = 'Selecciona al menos un campo para cambiar.'; operationError.hidden = false; return;
        }
        if (operation.action === 'ajustar_cantidad' && (!changes.delta || !changes.estado_material)) {
            operationError.textContent = 'Completa una diferencia entera y el estado de la cantidad.'; operationError.hidden = false; return;
        }
        operationPreviewButton.disabled = true;
        try {
            const { data } = await postJson(previewUrl, { accion: operation.action, objetivos: operation.targets, cambios: changes, motivo: operationReason.value.trim() });
            operation.uuid = data.uuid;
            operation.confirmUrl = data.confirm_url;
            renderScope(data.alcance, data.estado);
            if (data.estado === 'previewed') {
                operationModalElement.classList.add('is-previewing');
                document.querySelector('[data-operation-title]').textContent = 'Vista previa de cambios';
                document.querySelector('[data-operation-description]').hidden = true;
                operationFields.hidden = true;
                operationReasonField.hidden = true;
                operationPreviewButton.hidden = true;
                operationConfirmButton.hidden = false;
                operationConfirmButton.focus({ preventScroll: true });
            }
            else {
                operationError.textContent = data.estado === 'blocked' ? 'La operación está bloqueada. Revisa las condiciones anteriores antes de intentar otra vez.' : 'La previsualización requiere una nueva revisión.';
                operationError.hidden = false;
            }
        } catch (error) {
            operationError.textContent = error.message; operationError.hidden = false;
        } finally {
            operationPreviewButton.disabled = false;
        }
    });

    const invalidateOperationPreview = () => {
        if (!operation?.uuid) return;
        operation.uuid = null;
        operation.confirmUrl = null;
        operationConfirmButton.hidden = true;
        operationScope.hidden = true;
        operationSuccess.hidden = true;
        operationError.textContent = 'Los datos cambiaron. Vuelve a previsualizar antes de confirmar.';
        operationError.hidden = false;
    };
    operationForm?.addEventListener('input', invalidateOperationPreview);
    operationForm?.addEventListener('change', invalidateOperationPreview);

    operationConfirmButton?.addEventListener('click', async () => {
        if (!operation?.confirmUrl) return;
        operationConfirmButton.disabled = true;
        try {
            const { data } = await postJson(operation.confirmUrl, {});
            renderScope(data.alcance, data.estado);
            if (data.estado === 'confirmed') {
                document.querySelector('[data-operation-close]').textContent = 'Cerrar';
                document.querySelector('[data-operation-title]').textContent = 'Resultado de cambios';
                operationConfirmButton.hidden = true;
                operationPreviewButton.hidden = true;
                operationSuccess.textContent = data.idempotente ? 'La operación ya estaba confirmada; no se duplicó.' : 'La operación quedó confirmada y registrada en la bitácora.';
                operationSuccess.hidden = false;
                clearSelection();
                focusReturn = searchInput;
                await loadPage(1, { quiet: true });
            } else {
                operationConfirmButton.hidden = true;
                operationError.textContent = 'El estado cambió desde la vista previa. No se aplicaron cambios; vuelve a previsualizar.';
                operationError.hidden = false;
            }
        } catch (error) {
            operationError.textContent = error.message; operationError.hidden = false;
        } finally {
            operationConfirmButton.disabled = false;
        }
    });

    filterPanel?.classList.add('js-mobile-filter-collapsed');
    if (window.matchMedia('(max-width: 767.98px)').matches) filterPanel?.classList.remove('is-mobile-open');
    updateFilterBadge();
    updateExportUrl();
    updateSelectionToolbar();
}
