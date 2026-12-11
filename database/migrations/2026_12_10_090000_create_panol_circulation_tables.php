<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('panol_alumnos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('panol_id')->constrained('panoles')->restrictOnDelete();
            $table->text('rut_cifrado');
            $table->string('rut_busqueda', 64);
            $table->string('nombre', 180);
            $table->foreignId('registrado_por')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['panol_id', 'rut_busqueda']);
            $table->index(['panol_id', 'nombre']);
        });

        Schema::create('panol_prestamos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('panol_id')->constrained('panoles')->restrictOnDelete();
            $table->foreignId('alumno_id')->constrained('panol_alumnos')->restrictOnDelete();
            $table->foreignId('entregado_por')->constrained('users')->restrictOnDelete();
            $table->dateTime('vence_at');
            $table->string('estado', 24)->default('open');
            $table->uuid('idempotency_key');
            $table->string('contenido_hash', 64);
            $table->dateTime('cerrado_at')->nullable();
            $table->timestamps();
            $table->unique(['panol_id', 'idempotency_key']);
            $table->index(['panol_id', 'alumno_id', 'estado', 'vence_at']);
        });

        Schema::create('panol_prestamo_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('prestamo_id')->constrained('panol_prestamos')->restrictOnDelete();
            $table->string('tipo', 16);
            $table->foreignId('unidad_id')->nullable()->constrained('panol_unidades')->restrictOnDelete();
            $table->foreignId('saldo_id')->nullable()->constrained('panol_saldos')->restrictOnDelete();
            $table->unsignedInteger('cantidad');
            $table->string('material_snapshot', 320);
            $table->string('ubicacion_snapshot', 120);
            $table->string('codigo_snapshot', 100)->nullable();
            $table->string('serial_snapshot', 180)->nullable();
            $table->unsignedInteger('devuelta')->default(0);
            $table->dateTime('devuelta_at')->nullable();
            $table->string('condicion_devolucion', 24)->nullable();
            $table->timestamps();
            $table->index(['unidad_id', 'devuelta_at']);
            $table->index(['saldo_id', 'devuelta_at']);
        });

        Schema::create('panol_devoluciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('panol_id')->constrained('panoles')->restrictOnDelete();
            $table->foreignId('prestamo_id')->constrained('panol_prestamos')->restrictOnDelete();
            $table->foreignId('recibido_por')->constrained('users')->restrictOnDelete();
            $table->uuid('idempotency_key');
            $table->string('contenido_hash', 64);
            $table->dateTime('recibida_at');
            $table->timestamps();
            $table->unique(['panol_id', 'idempotency_key']);
            $table->index(['prestamo_id', 'recibida_at']);
        });

        Schema::create('panol_incidencias', function (Blueprint $table) {
            $table->id();
            $table->foreignId('panol_id')->constrained('panoles')->restrictOnDelete();
            $table->foreignId('prestamo_item_id')->constrained('panol_prestamo_items')->restrictOnDelete();
            $table->foreignId('devolucion_id')->constrained('panol_devoluciones')->restrictOnDelete();
            $table->foreignId('registrada_por')->constrained('users')->restrictOnDelete();
            $table->string('detalle', 500);
            $table->string('estado', 24)->default('open');
            $table->foreignId('resuelta_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('resuelta_at')->nullable();
            $table->string('resolucion', 500)->nullable();
            $table->timestamps();
            $table->index(['panol_id', 'estado']);
            $table->unique('prestamo_item_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('panol_incidencias');
        Schema::dropIfExists('panol_devoluciones');
        Schema::dropIfExists('panol_prestamo_items');
        Schema::dropIfExists('panol_prestamos');
        Schema::dropIfExists('panol_alumnos');
    }
};
