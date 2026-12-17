<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const CODE_INDEX = 'panol_unidades_codigo_instituto_canonico_unique';

    private const SEARCH_INDEX = 'panol_materiales_busqueda_normalizada_index';

    public function up(): void
    {
        $this->assertNoHistoricCodeCollisions();

        Schema::table('panol_materiales', function (Blueprint $table): void {
            if (! Schema::hasColumn('panol_materiales', 'nombre_visible')) {
                $table->string('nombre_visible', 180)->nullable();
            }
            if (! Schema::hasColumn('panol_materiales', 'busqueda_normalizada')) {
                $table->string('busqueda_normalizada', 768)->default('');
            }
        });
        $this->backfillMaterialSearch();
        $this->addSearchIndex();

        foreach (['panol_unidades', 'panol_saldos'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName): void {
                if (! Schema::hasColumn($tableName, 'retirado_at')) {
                    $table->dateTime('retirado_at')->nullable();
                }
                if (! Schema::hasColumn($tableName, 'retirado_por')) {
                    $table->foreignId('retirado_por')->nullable()->constrained('users')->restrictOnDelete();
                }
                if (! Schema::hasColumn($tableName, 'motivo_baja')) {
                    $table->text('motivo_baja')->nullable();
                }
            });
        }

        if (! Schema::hasColumn('bitacora', 'panol_id')) {
            Schema::table('bitacora', function (Blueprint $table): void {
                $table->foreignId('panol_id')->nullable()->constrained('panoles')->restrictOnDelete();
                $table->index(['panol_id', 'creado_at'], 'bitacora_panol_creado_at_index');
            });
        }

        if (! Schema::hasTable('panol_catalogo_operaciones')) {
            Schema::create('panol_catalogo_operaciones', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->foreignId('panol_id')->constrained('panoles')->restrictOnDelete();
                $table->foreignId('creado_por')->constrained('users')->restrictOnDelete();
                $table->foreignId('confirmado_por')->nullable()->constrained('users')->restrictOnDelete();
                $table->string('accion', 24);
                $table->string('estado', 24)->default('previewed');
                $table->text('motivo');
                $table->json('objetivos_json');
                $table->json('cambios_json');
                $table->json('alcance_json');
                $table->string('huella_estado', 64);
                $table->dateTime('confirmado_at')->nullable();
                $table->timestamps();
                $table->index(['panol_id', 'estado', 'created_at'], 'panol_catalog_ops_scope_state_index');
            });
        }

        // Add this after SQLite's table rebuilds above: its schema-copy path
        // otherwise turns generated columns into ordinary columns.
        $this->addCanonicalInstitutionCode();
        $this->assertNoHistoricCodeCollisions();
        $this->addCodeUniqueIndex();
    }

    public function down(): void
    {
        Schema::dropIfExists('panol_catalogo_operaciones');

        if (Schema::hasColumn('bitacora', 'panol_id')) {
            Schema::table('bitacora', fn (Blueprint $table) => $table->dropForeign(['panol_id']));
            Schema::table('bitacora', fn (Blueprint $table) => $table->dropIndex('bitacora_panol_creado_at_index'));
            Schema::table('bitacora', fn (Blueprint $table) => $table->dropColumn('panol_id'));
        }

        foreach (['panol_unidades', 'panol_saldos'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName): void {
                foreach (['retirado_por', 'retirado_at', 'motivo_baja'] as $column) {
                    if (Schema::hasColumn($tableName, $column)) {
                        if ($column === 'retirado_por') {
                            $table->dropConstrainedForeignId($column);
                        } else {
                            $table->dropColumn($column);
                        }
                    }
                }
            });
        }

        if (Schema::hasTable('panol_materiales')) {
            Schema::table('panol_materiales', function (Blueprint $table): void {
                if ($this->indexExists(self::SEARCH_INDEX, 'panol_materiales')) {
                    $table->dropIndex(self::SEARCH_INDEX);
                }
                $columns = array_values(array_filter(['nombre_visible', 'busqueda_normalizada'], fn (string $column): bool => Schema::hasColumn('panol_materiales', $column)));
                if ($columns !== []) {
                    $table->dropColumn($columns);
                }
            });
        }

        if ($this->indexExists(self::CODE_INDEX, 'panol_unidades')) {
            $this->dropIndex(self::CODE_INDEX, 'panol_unidades');
        }
        if (Schema::hasColumn('panol_unidades', 'codigo_instituto_canonico')) {
            Schema::table('panol_unidades', fn (Blueprint $table) => $table->dropColumn('codigo_instituto_canonico'));
        }
    }

    private function addCanonicalInstitutionCode(): void
    {
        if (Schema::hasColumn('panol_unidades', 'codigo_instituto_canonico')) {
            return;
        }

        $driver = DB::getDriverName();
        $storage = $driver === 'mysql' ? 'STORED' : 'VIRTUAL';
        DB::statement("ALTER TABLE panol_unidades ADD COLUMN codigo_instituto_canonico VARCHAR(100) GENERATED ALWAYS AS (LOWER(NULLIF(TRIM(codigo_instituto), ''))) {$storage}");
    }

    private function assertNoHistoricCodeCollisions(): void
    {
        $groups = [];
        $invalidIds = [];
        DB::table('panol_unidades')->whereNotNull('codigo_instituto')->orderBy('id')->chunkById(500, function ($units) use (&$groups, &$invalidIds): void {
            foreach ($units as $unit) {
                $code = trim((string) $unit->codigo_instituto);
                if ($code === '') {
                    continue;
                }
                if (preg_match('/[^\x20-\x7E]/', $code) === 1) {
                    $invalidIds[] = (int) $unit->id;

                    continue;
                }
                $groups[strtolower($code)][] = (int) $unit->id;
            }
        });

        $collisions = array_filter($groups, fn (array $ids): bool => count($ids) > 1);
        if ($collisions !== [] || $invalidIds !== []) {
            $report = [];
            foreach ($collisions as $ids) {
                $report[] = ['grupo' => 'codigo_equivalente', 'unidad_ids' => $ids, 'cantidad' => count($ids)];
            }
            if ($invalidIds !== []) {
                $report[] = ['grupo' => 'codigo_no_ascii', 'unidad_ids' => $invalidIds, 'cantidad' => count($invalidIds)];
            }
            throw new RuntimeException('No se puede activar la unicidad global de código institucional: hay colisiones históricas o códigos no ASCII. Concilia manualmente estos grupos antes de migrar (sin cambios automáticos): '.json_encode($report, JSON_THROW_ON_ERROR));
        }
    }

    private function addCodeUniqueIndex(): void
    {
        if (! $this->indexExists(self::CODE_INDEX, 'panol_unidades')) {
            DB::statement('CREATE UNIQUE INDEX '.self::CODE_INDEX.' ON panol_unidades (codigo_instituto_canonico)');
        }
    }

    private function backfillMaterialSearch(): void
    {
        if (! Schema::hasColumn('panol_materiales', 'nombre_visible')) {
            return;
        }

        DB::table('panol_materiales')->orderBy('id')->chunkById(500, function ($materials): void {
            foreach ($materials as $material) {
                $label = trim((string) ($material->nombre_visible ?? '')) ?: trim((string) $material->categoria);
                $parts = [$label, $material->categoria, $material->marca, $material->modelo];
                $text = \Illuminate\Support\Str::ascii(mb_strtolower(implode(' ', array_filter($parts, fn ($value) => is_string($value) && trim($value) !== ''))));
                $normalized = (string) preg_replace('/[\s\p{Z}]+/u', '', $text);
                DB::table('panol_materiales')->where('id', $material->id)->update(['nombre_visible' => $label, 'busqueda_normalizada' => mb_substr($normalized, 0, 768)]);
            }
        });
    }

    private function addSearchIndex(): void
    {
        if (! $this->indexExists(self::SEARCH_INDEX, 'panol_materiales')) {
            DB::statement('CREATE INDEX '.self::SEARCH_INDEX.' ON panol_materiales (busqueda_normalizada)');
        }
    }

    private function indexExists(string $index, string $table): bool
    {
        if (DB::getDriverName() === 'mysql') {
            return DB::table('information_schema.statistics')->where('table_schema', DB::getDatabaseName())->where('table_name', $table)->where('index_name', $index)->exists();
        }

        return collect(DB::select("PRAGMA index_list('{$table}')"))->contains(fn (object $item) => $item->name === $index);
    }

    private function dropIndex(string $index, string $table): void
    {
        DB::statement(DB::getDriverName() === 'mysql' ? "DROP INDEX {$index} ON {$table}" : "DROP INDEX {$index}");
    }
};
