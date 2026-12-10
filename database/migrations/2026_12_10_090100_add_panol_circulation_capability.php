<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('panol_membresias', function (Blueprint $table) {
            $table->boolean('puede_operar_prestamos')->default(false);
            $table->boolean('puede_resolver_incidencias')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('panol_membresias', function (Blueprint $table) {
            $table->dropColumn(['puede_resolver_incidencias', 'puede_operar_prestamos']);
        });
    }
};
