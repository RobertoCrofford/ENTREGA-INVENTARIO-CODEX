@extends('layouts.app')
@section('title', 'Historial de préstamos · Pañol')
@section('content')
<section class="panol-page panol-history-page">
    <nav class="panol-breadcrumb" aria-label="Ruta de navegación"><ol><li><a href="{{ route('dashboard') }}">Inventario</a></li><li><a href="{{ route('panoles.index') }}">Pañol</a></li><li aria-current="page">Historial</li></ol></nav>
    <header class="panol-heading"><div><span class="panol-eyebrow">{{ $panol->nombre }}</span><h1>Historial de préstamos</h1><p>Consulta movimientos por alumno o material.</p></div><a class="btn btn-outline-primary" href="{{ route('panoles.circulation.index', $panol) }}">Volver al mostrador</a></header>
    @if($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif
    <div class="panol-history-filters">
        <form method="POST" action="{{ route('panoles.circulation.history.student', $panol) }}">@csrf<label class="form-label" for="history-rut">Buscar por RUT</label><div class="panol-inline-fields"><input class="form-control" id="history-rut" name="rut" maxlength="20" autocomplete="off" required><button class="btn btn-outline-primary" type="submit">Buscar alumno</button></div></form>
        <form method="POST" action="{{ route('panoles.circulation.history.material', $panol) }}">@csrf<label class="form-label" for="history-material">Buscar por material</label><div class="panol-inline-fields"><input class="form-control" id="history-material" name="material" value="{{ $materialTerm ?? '' }}" maxlength="120" required><button class="btn btn-outline-primary" type="submit">Buscar material</button></div></form>
    </div>
    <section class="panol-card panol-history-list"><div class="panol-card-header"><h2>Movimientos</h2></div>
        @forelse($loans as $loan)
            @php($dueLocal = \Carbon\CarbonImmutable::createFromFormat('Y-m-d H:i:s', $loan->vence_at, 'UTC')->setTimezone('America/Santiago'))
            <article class="panol-loan-row">
                <div>
                    <strong>{{ $loan->student->nombre }}</strong>
                    @foreach($loan->items as $item)
                        <span>{{ $item->material_snapshot }} · {{ $item->ubicacion_snapshot }} · {{ $item->cantidad }} unidades{{ $item->codigo_snapshot ? ' · '.$item->codigo_snapshot : '' }}</span>
                        <small>{{ $item->devuelta }} de {{ $item->cantidad }} unidades recibidas</small>
                        @if($item->condicion_devolucion === 'utilizable')
                            <small class="panol-return-condition">Devolución íntegra y utilizable.</small>
                        @elseif($item->condicion_devolucion === 'incidencia')
                            @php($incident = $item->incidents->sortByDesc('id')->first())
                            <small class="panol-return-condition">Devuelto con incidencia · {{ $incident?->estado === 'resolved' ? 'Incidencia resuelta; material liberado.' : 'Pendiente de resolución.' }}</small>
                            @if($incident?->resolucion)
                                <small>Resolución: {{ $incident->resolucion }}</small>
                            @endif
                        @endif
                    @endforeach
                    <small>{{ $loan->estado === 'open' ? 'Abierto' : 'Cerrado' }} · Devolución {{ $dueLocal->format('d-m-Y H:i') }}</small>
                </div>
                <span class="panol-status">{{ $loan->estado === 'open' && $dueLocal->isPast() ? 'Vencido' : ($loan->estado === 'open' ? 'Pendiente' : 'Devuelto') }}</span>
            </article>
        @empty <div class="panol-empty">No hay movimientos que coincidan.</div>@endforelse
        {{ $loans->links() }}
    </section>
</section>
@endsection
