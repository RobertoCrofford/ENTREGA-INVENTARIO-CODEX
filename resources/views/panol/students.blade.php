@extends('layouts.app')

@section('title', 'Alumnos · Pañol · Inventario Institucional')

@section('content')
<section class="panol-page panol-students-page">
    <nav class="panol-breadcrumb" aria-label="Ruta de navegación"><ol><li><a href="{{ route('dashboard') }}">Inventario</a></li><li><a href="{{ route('panoles.index') }}">Pañol</a></li><li aria-current="page">Alumnos</li></ol></nav>
    <header class="panol-heading">
        <div><span class="panol-eyebrow">{{ $panol->nombre }}</span><h1>Alumnos</h1><p>Busca en el pañol activo por RUT.</p></div>
    </header>
    @include('panol._section-nav', ['panol' => $panol, 'contextCount' => $contextCount, 'activeSection' => 'students'])

    <section class="panol-card panol-student-search-card" aria-label="Búsqueda y resultado de alumno">
        <form method="POST" action="{{ route('panoles.students.search', $panol) }}" class="panol-student-search-form" autocomplete="off">
            @csrf
            <label class="form-label" for="student-rut-search">RUT del alumno</label>
            <div class="panol-student-search-row"><input class="form-control" id="student-rut-search" name="rut" value="{{ $rutValue }}" inputmode="text" maxlength="20" placeholder="12.345.678-9" aria-describedby="student-rut-search-help" required><button class="btn btn-primary" type="submit">Buscar</button></div>
        </form>
        <span id="student-rut-search-help" class="visually-hidden">El RUT se consulta solo dentro de este pañol y no se incluye en la dirección de la página.</span>

        @if($resultState === 'invalid')
            <div class="panol-student-response is-error" role="alert">{{ $errorMessage }}</div>
        @elseif($resultState === 'not-found')
            <div class="panol-student-response is-warning" role="status"><strong>Alumno no encontrado</strong><p>Revisa el RUT o consulta el registro autorizado.</p></div>
        @elseif($resultState === 'found')
            <section class="panol-student-response panol-student-result {{ $overdueLoanCount > 0 ? 'is-warning' : 'is-current' }}" aria-label="Ficha de {{ $student->nombre }}">
                <div class="panol-student-summary">
                    <strong>{{ $student->nombre }}</strong>
                    @if($loans->isNotEmpty())
                        <details class="panol-student-loans">
                            <summary aria-label="Ver préstamos vigentes y atrasos de {{ $student->nombre }}">RUT {{ $rutDisplay }} · {{ $openLoanCount }} {{ $openLoanCount === 1 ? 'préstamo vigente' : 'préstamos vigentes' }} · {{ $overdueLoanCount }} {{ $overdueLoanCount === 1 ? 'atraso' : 'atrasos' }}</summary>
                            <ul class="panol-student-loan-list">
                                @foreach($loans as $loan)
                                    @foreach($loan['items'] as $item)
                                        <li>{{ $loan['vencido'] ? 'Atrasado' : 'Vigente' }} · {{ $item['material'] }} · {{ $item['ubicacion'] }} · {{ $item['cantidad'] }} pendiente(s) · devolución {{ $loan['vence'] }}</li>
                                    @endforeach
                                @endforeach
                            </ul>
                        </details>
                    @else
                        <p>RUT {{ $rutDisplay }} · 0 préstamos vigentes · 0 atrasos</p>
                    @endif
                </div>
                <div class="panol-student-actions">
                    <a class="btn btn-outline-primary" href="{{ route('panoles.circulation.history', [$panol, 'alumno' => $student->id]) }}">Ver historial</a>
                    @if($openLoanCount > 0)<a class="btn btn-outline-primary" href="{{ route('panoles.circulation.index', [$panol, 'modo' => 'devolver']) }}">Ir a devolver</a>@endif
                </div>
            </section>
        @endif
    </section>
</section>
@endsection
