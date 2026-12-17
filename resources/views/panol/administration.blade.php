@extends('layouts.app')

@section('title', 'Administración de pañoles · Inventario Institucional')

@section('content')
<section class="panol-page panol-admin-page">
    <nav class="panol-breadcrumb" aria-label="Ruta de navegación">
        <ol><li><a href="{{ route('dashboard') }}">Inventario</a></li><li><a href="{{ route('panoles.index') }}">Pañol</a></li><li aria-current="page">Administración de pañoles</li></ol>
    </nav>
    <header class="panol-heading">
        <div><span class="panol-eyebrow">{{ $contextPanol ? 'Pañol de '.$contextPanol->nombre : 'Pañol' }}</span><h1>Administración de pañoles</h1><p>Gestiona pañoles, accesos y trazabilidad.</p></div>
    </header>
    @if($contextPanol)
        @include('panol._section-nav', ['panol' => $contextPanol, 'contextCount' => $contextCount, 'activeSection' => 'administration'])
    @endif
    @if($errors->any() && !old('_panel'))
        <div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>
    @endif

    <div class="panol-admin-grid">
        <section class="panol-admin-card" aria-labelledby="admin-panoles-title">
            <header class="panol-admin-card-header">
                <h2 id="admin-panoles-title">Pañoles</h2>
                @if($canManage)
                    <button class="btn btn-primary" type="button" data-bs-toggle="modal" data-bs-target="#admin-create">Crear pañol</button>
                @endif
            </header>
            @if($selectedPanol)
                <div class="panol-admin-record">
                    <p><strong>{{ $selectedPanol->nombre }}</strong> · {{ $selectedPanol->activo ? 'Activo' : 'Archivado' }} · {{ $selectedPanol->locations_count }} {{ $selectedPanol->locations_count === 1 ? 'ubicación' : 'ubicaciones' }}</p>
                    <p class="panol-admin-muted">{{ $selectedPanol->locations->pluck('nombre')->join(' y ') ?: 'Sin ubicaciones' }} · {{ $selectedPanol->memberships_count }} {{ $selectedPanol->memberships_count === 1 ? 'miembro' : 'miembros' }}</p>
                    @if($canManage && $selectedPanol->activo)
                        <div class="panol-admin-actions">
                            <button class="btn btn-outline-primary" type="button" data-bs-toggle="modal" data-bs-target="#admin-access">Administrar accesos</button>
                            <button class="btn btn-outline-primary" type="button" data-bs-toggle="modal" data-bs-target="#admin-archive">Archivar</button>
                        </div>
                    @endif
                </div>
            @else
                <p class="panol-admin-muted">Selecciona un pañol en el filtro para consultar sus accesos y estado.</p>
            @endif
            @if($canManage && ! $canViewAudit)
                <form method="GET" action="{{ route('panoles.admin.index') }}" class="mt-3">
                    <label class="form-label" for="managed-panol">Pañol</label>
                    <select class="form-select" id="managed-panol" name="panol_id" data-admin-auto-submit>
                        @foreach($panoles as $option)<option value="{{ $option->id }}" @selected($selectedPanolId == $option->id)>{{ $option->nombre }} · {{ $option->activo ? 'activo' : 'archivado' }}</option>@endforeach
                    </select>
                    <noscript><button class="btn btn-outline-primary mt-2" type="submit">Seleccionar</button></noscript>
                </form>
            @endif
        </section>

        @if($canViewAudit)
            <section class="panol-admin-card" aria-labelledby="admin-audit-title">
                <header class="panol-admin-card-header"><h2 id="admin-audit-title">Bitácora</h2></header>
                <form method="GET" action="{{ route('panoles.admin.index') }}">
                    <label class="form-label" for="audit-panol">Filtrar por pañol</label>
                    <select class="form-select" id="audit-panol" name="panol_id" data-admin-auto-submit>
                        <option value="" @selected($selectedPanolId === null)>Todos los pañoles</option>
                        @foreach($panoles as $option)<option value="{{ $option->id }}" @selected($selectedPanolId == $option->id)>{{ $option->nombre }} · {{ $option->activo ? 'activo' : 'archivado' }}</option>@endforeach
                    </select>
                    <noscript><button class="btn btn-outline-primary mt-2" type="submit">Filtrar</button></noscript>
                </form>
                <p class="panol-admin-muted mb-1">Actor · fecha · operación · entidad · lote</p>
                @if($event = $events->first())
                    <p class="panol-admin-event"><strong>{{ $event->actor_name ?? 'Sistema' }}</strong> · {{ $event->action_label }}<br><small>{{ $event->created_local }} · {{ $event->batch_label }}</small></p>
                @else
                    <p class="panol-admin-muted">No hay movimientos para este filtro.</p>
                @endif
                <button class="btn btn-outline-primary" type="button" data-bs-toggle="modal" data-bs-target="#admin-audit">Ver cambios</button>
            </section>
        @endif
    </div>
    @if($canManage)<p class="panol-admin-muted mt-3">Accesos administrativos disponibles para Superadministrador autorizado.</p>@endif
</section>

@if($canManage)
    <div class="modal fade panol-admin-modal" id="admin-create" tabindex="-1" aria-labelledby="admin-create-title" aria-hidden="true" @if(old('_panel') === 'create') data-admin-open @endif>
        <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
            <form method="POST" action="{{ route('panoles.admin.store') }}">
                @csrf<input type="hidden" name="_panel" value="create">
                <div class="modal-header"><h2 class="modal-title" id="admin-create-title">Crear pañol</h2><button class="panol-admin-close" type="button" data-bs-dismiss="modal" aria-label="Cerrar">×</button></div>
                <div class="modal-body">
                    @if(old('_panel') === 'create' && $errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif
                    <label class="form-label" for="admin-name">Nombre</label><input class="form-control" id="admin-name" name="nombre" value="{{ old('nombre') }}" maxlength="160" required>
                    <p class="panol-admin-muted mt-2 mb-0">La creación no concede accesos operativos.</p>
                </div>
                <div class="modal-footer"><button class="btn btn-outline-primary" type="button" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary" type="submit">Crear pañol</button></div>
            </form>
        </div></div>
    </div>

    @if($selectedPanol && $selectedPanol->activo)
        <div class="modal fade panol-admin-modal" id="admin-access" tabindex="-1" aria-labelledby="admin-access-title" aria-hidden="true" @if(old('_panel') === 'access') data-admin-open @endif>
            <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
                <div class="modal-header"><h2 class="modal-title" id="admin-access-title" data-admin-access-title>Membresías · {{ $selectedPanol->nombre }}</h2><button class="panol-admin-close" type="button" data-bs-dismiss="modal" aria-label="Cerrar">×</button></div>
                <div data-admin-access-main>
                    <div class="modal-body">
                        @if(old('_panel') === 'access' && $errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif
                        @forelse($memberships as $membership)
                            <p class="panol-admin-member"><span><strong>{{ $membership->user?->name ?? 'Usuario' }}</strong> · {{ $membership->profile_label }}</span>
                                <button class="btn btn-outline-primary" type="button" data-admin-revoke="{{ $membership->user_id }}">Revocar acceso</button>
                            </p>
                        @empty
                            <p class="panol-admin-muted">Este pañol aún no tiene accesos asignados.</p>
                        @endforelse
                        <form method="POST" action="{{ route('panoles.admin.access.assign', $selectedPanol) }}" id="admin-assign-form">
                            @csrf<input type="hidden" name="_panel" value="access">
                            <div class="mb-3"><label class="form-label" for="admin-user">Usuario</label><select class="form-select" id="admin-user" name="user_id" required>
                                <option value="">Selecciona un usuario</option>
                                @foreach($activeUsers as $user)<option value="{{ $user->id }}" @selected(old('user_id') == $user->id)>{{ $user->name }}</option>@endforeach
                            </select></div>
                            <div><label class="form-label" for="admin-profile">Perfil</label><select class="form-select" id="admin-profile" name="perfil" required>
                                @foreach($profiles as $code => $profile)<option value="{{ $code }}" @selected(old('perfil', 'encargado') === $code)>{{ $profile['label'] }}</option>@endforeach
                            </select></div>
                        </form>
                    </div>
                    <div class="modal-footer"><button class="btn btn-outline-primary" type="button" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary" type="submit" form="admin-assign-form">Asignar acceso</button></div>
                </div>
                @foreach($memberships as $membership)
                    <div data-admin-revoke-panel="{{ $membership->user_id }}" hidden>
                        <form method="POST" action="{{ route('panoles.admin.access.revoke', [$selectedPanol, $membership->user_id]) }}">
                            @csrf @method('DELETE')<input type="hidden" name="_panel" value="access">
                            <div class="modal-body"><p tabindex="-1" data-admin-revoke-heading>¿Revocar el acceso de <strong>{{ $membership->user?->name ?? 'este usuario' }}</strong> al pañol {{ $selectedPanol->nombre }}?</p><p class="panol-admin-warning">Se debe invalidar el acceso activo y registrar el cambio en bitácora.</p></div>
                            <div class="modal-footer"><button class="btn btn-outline-primary" type="button" data-admin-revoke-cancel>Cancelar</button><button class="btn btn-primary" type="submit">Confirmar revocación</button></div>
                        </form>
                    </div>
                @endforeach
            </div></div>
        </div>

        <div class="modal fade panol-admin-modal" id="admin-archive" tabindex="-1" aria-labelledby="admin-archive-title" aria-hidden="true" @if(old('_panel') === 'archive') data-admin-open @endif>
            <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
                <form method="POST" action="{{ route('panoles.admin.archive', $selectedPanol) }}">
                    @csrf<input type="hidden" name="_panel" value="archive">
                    <div class="modal-header"><h2 class="modal-title" id="admin-archive-title">Archivar pañol</h2><button class="panol-admin-close" type="button" data-bs-dismiss="modal" aria-label="Cerrar">×</button></div>
                    <div class="modal-body">
                        @if(old('_panel') === 'archive' && $errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif
                        @if(! $selectedPanol->archive_allowed)
                            @php
                                $pendingArchive = collect();
                                if ($selectedPanol->prestamos_abiertos > 0) {
                                    $pendingArchive->push($selectedPanol->prestamos_abiertos.' '.($selectedPanol->prestamos_abiertos === 1 ? 'préstamo abierto' : 'préstamos abiertos'));
                                }
                                if ($selectedPanol->incidencias_abiertas > 0) {
                                    $pendingArchive->push($selectedPanol->incidencias_abiertas.' '.($selectedPanol->incidencias_abiertas === 1 ? 'incidencia pendiente' : 'incidencias pendientes'));
                                }
                            @endphp
                            <div class="panol-admin-blocked" role="alert"><strong>Archivo bloqueado</strong><p>Hay {{ $pendingArchive->join(' y ') }}. Resuelve los pendientes antes de archivar.</p></div>
                        @else
                            <p>Se archivará <strong>{{ $selectedPanol->nombre }}</strong> y se deshabilitarán sus accesos operativos.</p>
                        @endif
                        <p>Se conservarán historial y bitácora.</p>
                    </div>
                    <div class="modal-footer"><button class="btn btn-outline-primary" type="button" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary" type="submit" @disabled(! $selectedPanol->archive_allowed)>Archivar pañol</button></div>
                </form>
            </div></div>
        </div>
    @endif
@endif

@if($canViewAudit)
    <div class="modal fade panol-admin-modal" id="admin-audit" tabindex="-1" aria-labelledby="admin-audit-title" aria-hidden="true" @if(request('panel') === 'bitacora') data-admin-open @endif>
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable"><div class="modal-content">
            <div class="modal-header"><h2 class="modal-title" id="admin-audit-title">Bitácora de pañoles</h2><button class="panol-admin-close" type="button" data-bs-dismiss="modal" aria-label="Cerrar">×</button></div>
            <div class="modal-body">
                <form method="GET" action="{{ route('panoles.admin.index') }}" class="panol-admin-audit-filters">
                    <input type="hidden" name="panel" value="bitacora">
                    <div><label class="form-label" for="log-panol">Pañol</label><select class="form-select" id="log-panol" name="panol_id"><option value="">Todos</option>@foreach($panoles as $option)<option value="{{ $option->id }}" @selected($selectedPanolId == $option->id)>{{ $option->nombre }} · {{ $option->activo ? 'activo' : 'archivado' }}</option>@endforeach</select></div>
                    <div><label class="form-label" for="log-query">Actor, entidad o lote</label><input class="form-control" id="log-query" name="q" maxlength="120" value="{{ $filters['q'] ?? '' }}"></div>
                    <div><label class="form-label" for="log-action">Operación</label><input class="form-control" id="log-action" name="accion" maxlength="80" value="{{ $filters['accion'] ?? '' }}" placeholder="Código de operación"></div>
                    <div><label class="form-label" for="log-from">Desde</label><input class="form-control" type="date" id="log-from" name="desde" value="{{ $filters['desde'] ?? '' }}"></div>
                    <div><label class="form-label" for="log-to">Hasta</label><input class="form-control" type="date" id="log-to" name="hasta" value="{{ $filters['hasta'] ?? '' }}"></div>
                    <div><button class="btn btn-primary" type="submit">Filtrar bitácora</button></div>
                </form>
                <div class="panol-admin-log-list">
                    @forelse($events as $event)
                        <article><strong>{{ $event->actor_name ?? 'Sistema' }}</strong> · {{ $event->action_label }}
                            <p class="panol-admin-muted mb-1">{{ $event->created_local }} · {{ $event->entity_label }} · {{ $event->batch_label }}</p>
                            @if($event->reason_safe)<p class="mb-1">{{ $event->reason_safe }}</p>@endif
                            @if($event->changes->isNotEmpty())
                                <details><summary>Ver cambios</summary><dl>@foreach($event->changes as $change)<div><dt>{{ $change['field'] }}</dt><dd>{{ $change['before'] }} → {{ $change['after'] }}</dd></div>@endforeach</dl></details>
                            @endif
                        </article>
                    @empty
                        <p>No hay movimientos para estos filtros.</p>
                    @endforelse
                </div>
                {{ $events->links() }}
            </div>
            <div class="modal-footer"><button class="btn btn-outline-primary" type="button" data-bs-dismiss="modal">Cerrar</button></div>
        </div></div>
    </div>
@endif
@endsection

@push('scripts')
    @vite('resources/js/panol-administration.js')
@endpush
