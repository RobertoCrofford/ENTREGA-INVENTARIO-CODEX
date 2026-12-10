<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('panoles', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 80)->unique();
            $table->string('nombre', 160);
            $table->boolean('activo')->default(true);
            $table->foreignId('creado_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('panol_membresias', function (Blueprint $table) {
            $table->id();
            $table->foreignId('panol_id')->constrained('panoles')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->boolean('puede_consultar')->default(false);
            $table->boolean('puede_gestionar_catalogo')->default(false);
            $table->boolean('puede_importar')->default(false);
            $table->boolean('puede_confirmar_importacion')->default(false);
            $table->boolean('puede_descargar')->default(false);
            $table->timestamps();
            $table->unique(['panol_id', 'user_id']);
        });

        Schema::create('panol_ubicaciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('panol_id')->constrained('panoles')->restrictOnDelete();
            $table->string('nombre', 120);
            $table->string('clave_normalizada', 64);
            $table->boolean('activo')->default(true);
            $table->timestamps();
            $table->unique(['panol_id', 'clave_normalizada']);
        });

        Schema::create('panol_materiales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('panol_id')->constrained('panoles')->restrictOnDelete();
            $table->string('clave_normalizada', 64);
            $table->string('categoria', 120);
            $table->string('marca', 120)->nullable();
            $table->string('modelo', 180);
            $table->foreignId('creado_por')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['panol_id', 'clave_normalizada']);
            $table->index(['panol_id', 'categoria', 'modelo']);
        });

        Schema::create('panol_importaciones', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('panol_id')->constrained('panoles')->restrictOnDelete();
            $table->string('archivo_nombre', 255);
            $table->string('archivo_ruta', 500);
            $table->string('estado', 24)->default('needs_review');
            $table->unsignedInteger('filas_total')->default(0);
            $table->unsignedInteger('filas_aceptadas')->default(0);
            $table->unsignedInteger('filas_revision')->default(0);
            $table->unsignedInteger('filas_bloqueadas')->default(0);
            $table->json('hojas_json')->nullable();
            $table->string('contenido_revision', 64);
            $table->foreignId('creado_por')->constrained('users')->restrictOnDelete();
            $table->foreignId('confirmado_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('confirmado_at')->nullable();
            $table->timestamps();
            $table->index(['panol_id', 'estado', 'created_at']);
        });

        Schema::create('panol_unidades', function (Blueprint $table) {
            $table->id();
            $table->foreignId('panol_id')->constrained('panoles')->restrictOnDelete();
            $table->foreignId('material_id')->constrained('panol_materiales')->restrictOnDelete();
            $table->foreignId('ubicacion_id')->constrained('panol_ubicaciones')->restrictOnDelete();
            $table->foreignId('activo_institucional_id')->nullable()->unique()->constrained('activos')->restrictOnDelete();
            $table->string('codigo_instituto', 100)->nullable();
            $table->string('serial', 180)->nullable();
            $table->string('estado_material', 120)->nullable();
            $table->text('comentario')->nullable();
            $table->string('disponibilidad', 24)->default('disponible');
            $table->string('identidad_origen', 64);
            $table->foreignId('importacion_origen_id')->nullable()->constrained('panol_importaciones')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['panol_id', 'identidad_origen']);
            $table->index(['panol_id', 'serial']);
            $table->index(['panol_id', 'ubicacion_id', 'disponibilidad']);
        });

        Schema::create('panol_saldos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('panol_id')->constrained('panoles')->restrictOnDelete();
            $table->foreignId('material_id')->constrained('panol_materiales')->restrictOnDelete();
            $table->foreignId('ubicacion_id')->constrained('panol_ubicaciones')->restrictOnDelete();
            $table->unsignedInteger('cantidad')->default(0);
            $table->string('disponibilidad', 24)->default('disponible');
            $table->string('identidad_origen', 64);
            $table->foreignId('importacion_origen_id')->nullable()->constrained('panol_importaciones')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['panol_id', 'identidad_origen']);
            $table->unique(['panol_id', 'material_id', 'ubicacion_id']);
            $table->index(['panol_id', 'ubicacion_id', 'cantidad']);
        });

        Schema::create('panol_condiciones_saldo', function (Blueprint $table) {
            $table->id();
            $table->foreignId('saldo_id')->constrained('panol_saldos')->restrictOnDelete();
            $table->string('condicion_clave', 64);
            $table->string('estado_material', 120)->nullable();
            $table->unsignedInteger('cantidad')->default(0);
            $table->timestamps();
            $table->unique(['saldo_id', 'condicion_clave']);
        });

        Schema::create('panol_importacion_filas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('importacion_id')->constrained('panol_importaciones')->restrictOnDelete();
            $table->string('hoja', 180);
            $table->unsignedInteger('fila');
            $table->json('datos_json');
            $table->json('tipos_celda_json')->nullable();
            $table->json('revision_json')->nullable();
            $table->string('resultado', 24)->default('accepted');
            $table->boolean('identificador_numerico_confirmado')->default(false);
            $table->string('clave_fila', 64)->nullable();
            $table->string('clave_grupo', 64)->nullable();
            $table->unsignedInteger('filas_grupo')->default(1);
            $table->json('activos_candidatos_json')->nullable();
            $table->foreignId('activo_resuelto_id')->nullable()->constrained('activos')->restrictOnDelete();
            $table->foreignId('unidad_creada_id')->nullable()->constrained('panol_unidades')->restrictOnDelete();
            $table->foreignId('saldo_creado_id')->nullable()->constrained('panol_saldos')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['importacion_id', 'hoja', 'fila']);
            $table->index(['importacion_id', 'resultado']);
            $table->index(['clave_grupo']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('panol_importacion_filas');
        Schema::dropIfExists('panol_condiciones_saldo');
        Schema::dropIfExists('panol_saldos');
        Schema::dropIfExists('panol_unidades');
        Schema::dropIfExists('panol_importaciones');
        Schema::dropIfExists('panol_materiales');
        Schema::dropIfExists('panol_ubicaciones');
        Schema::dropIfExists('panol_membresias');
        Schema::dropIfExists('panoles');
    }
};
