<?php

namespace Tests\Feature;

use App\Models\Panol;
use App\Models\PanolIncident;
use App\Models\PanolLocation;
use App\Models\PanolMaterial;
use App\Models\PanolMembership;
use App\Models\PanolStock;
use App\Models\PanolStockCondition;
use App\Models\PanolUnit;
use App\Models\Role;
use App\Models\User;
use App\Services\Panol\CatalogManagementService;
use App\Services\Panol\CatalogQueryService;
use App\Services\Panol\CatalogXlsxExporter;
use App\Services\Panol\CirculationService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PanolCatalogManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private Panol $panol;

    private CatalogManagementService $catalog;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $role = Role::query()->where('codigo', Role::TECNICO)->firstOrFail();
        $this->actor = User::query()->create([
            'rol_id' => $role->id,
            'name' => 'Técnico de prueba',
            'email' => 'catalogo@example.test',
            'username' => 'tecnico-catalogo',
            'password' => 'Password1234',
            'activo' => true,
            'debe_cambiar_password' => false,
        ]);
        $this->panol = Panol::query()->create(['slug' => 'catalogo-prueba', 'nombre' => 'Pañol de prueba', 'activo' => true, 'creado_por' => $this->actor->id]);
        PanolMembership::query()->create([
            'panol_id' => $this->panol->id,
            'user_id' => $this->actor->id,
            'puede_consultar' => true,
            'puede_gestionar_catalogo' => true,
            'puede_operar_prestamos' => true,
            'puede_resolver_incidencias' => true,
        ]);
        $this->catalog = app(CatalogManagementService::class);
    }

    public function test_batch_rename_is_previewed_atomic_audited_and_idempotent(): void
    {
        $first = $this->unit('00001234');
        $second = $this->unit('00005678', $first->material_id);
        $operation = $this->preview('editar', [
            ['type' => 'unit', 'id' => $first->id],
            ['type' => 'unit', 'id' => $second->id],
        ], ['nombre_visible' => 'Kit de red', 'estado_material' => 'Revisado'], 'Corrección sintética por lote.');

        $this->assertSame('previewed', $operation->estado);
        $this->assertSame(2, $operation->alcance_json['cantidad_objetivos']);
        $this->assertSame(2, $operation->alcance_json['fichas_compartidas'][0]['unidades_afectadas']);
        $this->assertSame('Computador', $first->material->fresh()->nombre_visible);

        $result = $this->catalog->confirm($this->panol, $operation, $this->actor);
        $this->assertSame('confirmed', $result['status']);
        $this->assertSame('Kit de red', $first->material->fresh()->nombre_visible);
        $this->assertSame('Revisado', $first->fresh()->estado_material);
        $this->assertSame('Revisado', $second->fresh()->estado_material);

        $events = DB::table('bitacora')->where('correlation_id', $operation->uuid)->orderBy('id')->get();
        $this->assertCount(3, $events);
        $this->assertSame([$this->panol->id], $events->pluck('panol_id')->unique()->map(fn ($id) => (int) $id)->values()->all());
        $this->assertSame([$this->actor->id], $events->pluck('usuario_id')->unique()->map(fn ($id) => (int) $id)->values()->all());
        $this->assertSame(0, DB::table('notificaciones')->count());

        $retry = $this->catalog->confirm($this->panol, $operation->fresh(), $this->actor);
        $this->assertTrue($retry['idempotent']);
        $this->assertSame(3, DB::table('bitacora')->where('correlation_id', $operation->uuid)->count());
    }

    public function test_duplicate_global_code_blocks_the_whole_batch_and_database_index_rejects_direct_write(): void
    {
        $unit = $this->unit('00001234');
        $otherPanol = Panol::query()->create(['slug' => 'catalogo-secundario', 'nombre' => 'Pañol secundario', 'activo' => true, 'creado_por' => $this->actor->id]);
        PanolMembership::query()->create([
            'panol_id' => $otherPanol->id, 'user_id' => $this->actor->id,
            'puede_consultar' => true, 'puede_gestionar_catalogo' => true,
        ]);
        $other = $this->unit('00005678', null, $otherPanol);
        $this->assertSame('00001234', DB::table('panol_unidades')->where('id', $unit->id)->value('codigo_instituto'));
        $this->assertSame('00001234', DB::table('panol_unidades')->where('id', $unit->id)->value('codigo_instituto_canonico'));
        $this->assertSame(1, DB::table('panol_unidades')->where('codigo_instituto_canonico', '00001234')->count());
        $operation = $this->preview('editar', [['type' => 'unit', 'id' => $other->id]], ['codigo_instituto' => '00001234'], 'Conflicto sintético de código.', $otherPanol);

        $this->assertSame('blocked', $operation->estado);
        $this->assertSame('institutional_code_conflict', $operation->alcance_json['blockers'][0]['reason']);
        $result = $this->catalog->confirm($otherPanol, $operation, $this->actor);
        $this->assertSame('blocked', $result['status']);
        $this->assertSame('00005678', $other->fresh()->codigo_instituto);
        $this->assertSame('00001234', $unit->fresh()->codigo_instituto);

        $thirdLocation = $this->location($otherPanol, 'Bodega 3');
        $thirdMaterial = $this->material($otherPanol);
        try {
            PanolUnit::query()->create([
                'panol_id' => $otherPanol->id,
                'material_id' => $thirdMaterial->id,
                'ubicacion_id' => $thirdLocation->id,
                'codigo_instituto' => '00001234',
                'identidad_origen' => hash('sha256', 'another-unit'),
            ]);
            $this->fail('El índice global debe impedir un código ya registrado en otro pañol.');
        } catch (QueryException) {
            $this->assertSame(2, PanolUnit::query()->count());
        }
    }

    public function test_duplicate_codes_inside_a_batch_are_blocked_without_partial_changes(): void
    {
        $first = $this->unit('00001234');
        $second = $this->unit('00005678');
        $operation = $this->preview('editar', [
            ['type' => 'unit', 'id' => $first->id],
            ['type' => 'unit', 'id' => $second->id],
        ], ['codigo_instituto' => '00007777'], 'Conflicto de lote sintético.');

        $this->assertSame('blocked', $operation->estado);
        $result = $this->catalog->confirm($this->panol, $operation, $this->actor);
        $this->assertSame('blocked', $result['status']);
        $this->assertSame('00001234', $first->fresh()->codigo_instituto);
        $this->assertSame('00005678', $second->fresh()->codigo_instituto);
        $this->assertDatabaseCount('bitacora', 0);
    }

    public function test_stale_preview_requires_a_fresh_review_instead_of_overwriting_current_values(): void
    {
        $unit = $this->unit('00001234');
        $operation = $this->preview('editar', [['type' => 'unit', 'id' => $unit->id]], ['estado_material' => 'Revisado'], 'Edición sintética.');
        $unit->forceFill(['estado_material' => 'En uso'])->save();

        $result = $this->catalog->confirm($this->panol, $operation, $this->actor);

        $this->assertSame('needs_review', $result['status']);
        $this->assertSame('En uso', $unit->fresh()->estado_material);
        $this->assertSame('Computador', $unit->material->fresh()->nombre_visible);
        $this->assertSame(0, DB::table('bitacora')->where('correlation_id', $operation->uuid)->count());
    }

    public function test_operation_routes_return_preview_scope_and_confirm_idempotently(): void
    {
        $unit = $this->unit('00001234');
        $response = $this->actingAs($this->actor)->postJson(route('panoles.catalog.operations.preview', $this->panol), [
            'accion' => 'renombrar',
            'objetivos' => [['type' => 'unit', 'id' => $unit->id]],
            'cambios' => ['nombre_visible' => 'Kit de prueba'],
            'motivo' => 'Ajuste sintético.',
        ])->assertCreated()->assertJsonPath('estado', 'previewed')->assertJsonPath('alcance.cantidad_objetivos', 1);

        $confirmUrl = $response->json('confirm_url');
        $this->actingAs($this->actor)->postJson($confirmUrl)->assertOk()->assertJsonPath('estado', 'confirmed')->assertJsonPath('idempotente', false);
        $this->actingAs($this->actor)->postJson($confirmUrl)->assertOk()->assertJsonPath('estado', 'confirmed')->assertJsonPath('idempotente', true);
        $this->assertSame('Kit de prueba', $unit->material->fresh()->nombre_visible);
    }

    public function test_catalog_search_paginates_consistently_and_xlsx_exports_all_filtered_rows_as_text_and_numbers(): void
    {
        $material = $this->material($this->panol, 'Cámara USB', 'camara-usb');
        $material->forceFill(['nombre_visible' => 'Cámara USB', 'marca' => 'Genérica', 'modelo' => 'C-USB'])->save();
        for ($index = 1; $index <= 21; $index++) {
            $this->unit(sprintf('0000%04d', 1000 + $index), $material->id);
        }
        $literal = $this->material($this->panol, 'Cámara %_ USB', 'camara-literal');
        $literal->forceFill(['nombre_visible' => 'Cámara %_ USB'])->save();
        $this->unit('00002000', $literal->id);

        $firstPage = $this->actingAs($this->actor)->getJson(route('panoles.catalog.search', $this->panol).'?q=camarausb')
            ->assertOk()->assertJsonPath('pagination.total', 21)->assertJsonCount(20, 'rows');
        $this->assertSame('Cámara USB', $firstPage->json('rows.0.material'));
        $this->actingAs($this->actor)->getJson(route('panoles.catalog.search', $this->panol).'?q=camarausb&page=2')
            ->assertOk()->assertJsonPath('pagination.total', 21)->assertJsonCount(1, 'rows');
        $this->actingAs($this->actor)->getJson(route('panoles.catalog.search', $this->panol).'?q=00001001')
            ->assertOk()->assertJsonPath('pagination.total', 1)->assertJsonPath('rows.0.codigo', '00001001');
        $this->actingAs($this->actor)->getJson(route('panoles.catalog.search', $this->panol).'?q=camara%25_usb')
            ->assertOk()->assertJsonPath('pagination.total', 1)->assertJsonPath('rows.0.material', 'Cámara %_ USB');

        PanolMembership::query()->where('panol_id', $this->panol->id)->where('user_id', $this->actor->id)->update(['puede_descargar' => true]);
        $download = $this->actingAs($this->actor)->get(route('panoles.catalog.export', $this->panol).'?q=camarausb')
            ->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertStringContainsString('catalogo-catalogo-prueba-', (string) $download->headers->get('content-disposition'));
        $this->assertDatabaseHas('bitacora', ['panol_id' => $this->panol->id, 'accion' => 'exportar', 'entidad_tipo' => 'panol_catalogo']);

        $query = app(CatalogQueryService::class);
        $file = app(CatalogXlsxExporter::class)->create($query->iterate($this->panol, ['q' => 'camarausb'], app(CirculationService::class), 5));
        try {
            $zip = new \ZipArchive;
            $this->assertTrue($zip->open($file['path']) === true);
            $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
            $this->assertSame(21, $file['rows']);
            $this->assertSame(22, substr_count($sheet, '<row '));
            $this->assertStringContainsString('<c r="H2"><v>1</v></c>', $sheet);
            $this->assertStringContainsString('00001001', $sheet);
            $zip->close();
        } finally {
            @unlink($file['path']);
        }
    }

    public function test_catalog_search_and_export_are_scoped_to_the_panol_and_export_permission(): void
    {
        $unit = $this->unit('00001234');
        $otherPanol = Panol::query()->create(['slug' => 'catalogo-otra-bodega', 'nombre' => 'Otro pañol', 'activo' => true, 'creado_por' => $this->actor->id]);
        $otherUnit = $this->unit('00004321', null, $otherPanol);
        $this->actingAs($this->actor)->getJson(route('panoles.catalog.search', $this->panol).'?q=00004321')->assertOk()->assertJsonPath('pagination.total', 0);

        $this->actingAs($this->actor)->get(route('panoles.catalog.export', $this->panol))->assertForbidden();
        $this->assertSame('00004321', $otherUnit->fresh()->codigo_instituto);
        $this->assertSame('00001234', $unit->fresh()->codigo_instituto);
    }

    public function test_quantity_adjustment_cannot_consume_committed_stock_and_a_valid_adjustment_is_audited(): void
    {
        $stock = $this->stock(5);
        $otherStock = $this->stock(8, 'Bodega de herramientas');
        $student = app(CirculationService::class)->registerStudent($this->panol, $this->actor, '11.111.111-1', 'Alumno sintético');
        app(CirculationService::class)->checkout($this->panol, $student, $this->actor, '2027-01-15T18:00', (string) Str::uuid(), [
            ['tipo' => 'saldo', 'id' => $stock->id, 'cantidad' => 2],
        ]);

        $blocked = $this->preview('ajustar_cantidad', [
            ['type' => 'stock', 'id' => $stock->id],
            ['type' => 'stock', 'id' => $otherStock->id],
        ], ['delta' => -4], 'Ajuste que excede disponible.');
        $this->assertSame('blocked', $blocked->estado);
        $this->assertSame(5, $stock->fresh()->cantidad);
        $this->assertSame(8, $otherStock->fresh()->cantidad);
        $this->assertSame('quantity_below_committed', $blocked->alcance_json['blockers'][0]['reason']);

        $returned = app(CirculationService::class)->returnLoan($this->panol, \App\Models\PanolLoan::query()->firstOrFail(), $this->actor, (string) Str::uuid(), 'utilizable');
        $this->assertNotNull($returned->id);
        $allowed = $this->preview('ajustar_cantidad', [['type' => 'stock', 'id' => $stock->id]], ['delta' => -3], 'Ajuste sintético aprobado.');
        $result = $this->catalog->confirm($this->panol, $allowed, $this->actor);

        $this->assertSame('confirmed', $result['status']);
        $this->assertSame(2, $stock->fresh()->cantidad);
        $this->assertSame(2, (int) $stock->conditions()->sum('cantidad'));
        $this->assertDatabaseHas('bitacora', [
            'correlation_id' => $allowed->uuid,
            'panol_id' => $this->panol->id,
            'accion' => 'ajustar_cantidad_panol',
            'motivo' => 'Ajuste sintético aprobado.',
        ]);
    }

    public function test_logical_retirement_is_blocked_by_loan_or_incident_and_preserves_closed_history(): void
    {
        $unit = $this->unit('00001234');
        $student = app(CirculationService::class)->registerStudent($this->panol, $this->actor, '11.111.111-1', 'Alumno sintético');
        $circulation = app(CirculationService::class);
        $loan = $circulation->checkout($this->panol, $student, $this->actor, '2027-01-15T18:00', (string) Str::uuid(), [
            ['tipo' => 'unidad', 'id' => $unit->id],
        ]);

        $activeLoanRetirement = $this->preview('dar_baja', [['type' => 'unit', 'id' => $unit->id]], [], 'Baja bloqueada por préstamo.');
        $this->assertSame('blocked', $activeLoanRetirement->estado);
        $circulation->returnLoan($this->panol, $loan, $this->actor, (string) Str::uuid(), 'incidencia', 'Daño sintético pendiente.');
        $incidentRetirement = $this->preview('dar_baja', [['type' => 'unit', 'id' => $unit->id]], [], 'Baja bloqueada por incidencia.');
        $this->assertSame('blocked', $incidentRetirement->estado);

        $incident = PanolIncident::query()->firstOrFail();
        $circulation->resolveIncident($this->panol, $incident, $this->actor, 'Revisión sintética completada.', true);
        $retirement = $this->preview('dar_baja', [['type' => 'unit', 'id' => $unit->id]], [], 'Material no se mantendrá en catálogo.');
        $result = $circulationResult = $this->catalog->confirm($this->panol, $retirement, $this->actor);

        $this->assertSame('confirmed', $result['status']);
        $this->assertNotNull($unit->fresh()->retirado_at);
        $this->assertDatabaseHas('panol_prestamo_items', ['unidad_id' => $unit->id, 'prestamo_id' => $loan->id]);
        $this->assertDatabaseHas('panol_incidencias', ['id' => $incident->id, 'estado' => 'resolved']);
        $this->assertDatabaseHas('bitacora', ['correlation_id' => $retirement->uuid, 'accion' => 'dar_baja_logica_panol']);
        $this->assertNotNull($circulationResult['operation']->confirmado_at);
    }

    public function test_read_only_member_cannot_preview_and_cross_panol_targets_are_not_revealed(): void
    {
        $unit = $this->unit('00001234');
        $role = Role::query()->where('codigo', Role::TECNICO)->firstOrFail();
        $reader = User::query()->create([
            'rol_id' => $role->id, 'name' => 'Solo consulta', 'email' => 'consulta@example.test',
            'username' => 'solo-consulta', 'password' => 'Password1234', 'activo' => true, 'debe_cambiar_password' => false,
        ]);
        PanolMembership::query()->create(['panol_id' => $this->panol->id, 'user_id' => $reader->id, 'puede_consultar' => true]);

        $payload = ['accion' => 'renombrar', 'objetivos' => [['type' => 'unit', 'id' => $unit->id]], 'cambios' => ['nombre_visible' => 'Nuevo'], 'motivo' => 'Cambio sintético.'];
        $this->actingAs($reader)->postJson(route('panoles.catalog.operations.preview', $this->panol), $payload)->assertForbidden();

        $otherPanol = Panol::query()->create(['slug' => 'catalogo-ajeno', 'nombre' => 'Ajeno', 'activo' => true, 'creado_por' => $this->actor->id]);
        $otherUnit = $this->unit('00009876', null, $otherPanol);
        try {
            $this->preview('renombrar', [['type' => 'unit', 'id' => $otherUnit->id]], ['nombre_visible' => 'No revelar'], 'Prueba de alcance.', $this->panol);
            $this->fail('Una operación no puede seleccionar una fila de otro pañol.');
        } catch (\DomainException $exception) {
            $this->assertSame('Una o más filas seleccionadas ya no pertenecen al pañol activo.', $exception->getMessage());
        }
        $this->assertSame('00009876', $otherUnit->fresh()->codigo_instituto);
    }

    public function test_confirmation_rechecks_membership_and_archived_panol_after_preview(): void
    {
        $unit = $this->unit('00001234');
        $operation = $this->preview('renombrar', [['type' => 'unit', 'id' => $unit->id]], ['nombre_visible' => 'Nombre nuevo'], 'Corrección sintética.');
        $membership = PanolMembership::query()->where('panol_id', $this->panol->id)->where('user_id', $this->actor->id)->firstOrFail();
        $membership->forceFill(['puede_gestionar_catalogo' => false])->save();
        try {
            $this->catalog->confirm($this->panol, $operation, $this->actor);
            $this->fail('La revocación debe impedir confirmar cambios.');
        } catch (AuthorizationException) {
            $this->assertSame('Computador', $unit->material->fresh()->nombre_visible);
        }

        $membership->forceFill(['puede_gestionar_catalogo' => true])->save();
        $stalePanol = $this->panol->fresh();
        Panol::query()->whereKey($this->panol->id)->update(['activo' => false]);
        $this->expectException(AuthorizationException::class);
        $this->catalog->confirm($stalePanol, $operation, $this->actor);
    }

    private function preview(string $action, array $targets, array $changes, string $reason, ?Panol $panol = null): \App\Models\PanolCatalogOperation
    {
        return $this->catalog->preview($panol ?? $this->panol, $this->actor, $action, $targets, $changes, $reason);
    }

    private function unit(string $code, ?int $materialId = null, ?Panol $panol = null): PanolUnit
    {
        $panol ??= $this->panol;
        $material = $materialId ? PanolMaterial::query()->where('panol_id', $panol->id)->findOrFail($materialId) : $this->material($panol);
        $location = $this->location($panol, 'S201');

        return PanolUnit::query()->create([
            'panol_id' => $panol->id,
            'material_id' => $material->id,
            'ubicacion_id' => $location->id,
            'codigo_instituto' => $code,
            'serial' => 'SN-'.substr($code, -4),
            'estado_material' => 'Disponible',
            'disponibilidad' => 'disponible',
            'identidad_origen' => hash('sha256', 'code|'.strtolower($code)),
        ]);
    }

    private function stock(int $quantity, string $locationName = 'Bodega de cables'): PanolStock
    {
        $material = $this->material($this->panol, 'Cable de red', 'cable-demo');
        $location = $this->location($this->panol, $locationName);
        $stock = PanolStock::query()->create([
            'panol_id' => $this->panol->id,
            'material_id' => $material->id,
            'ubicacion_id' => $location->id,
            'cantidad' => $quantity,
            'disponibilidad' => 'disponible',
            'identidad_origen' => hash('sha256', 'stock-'.$quantity.'-'.$locationName),
        ]);
        PanolStockCondition::query()->create([
            'saldo_id' => $stock->id,
            'condicion_clave' => hash('sha256', 'operativo'),
            'estado_material' => 'Operativo',
            'cantidad' => $quantity,
        ]);

        return $stock;
    }

    private function material(Panol $panol, string $category = 'Computador', string $key = 'computador-demo'): PanolMaterial
    {
        return PanolMaterial::query()->firstOrCreate(
            ['panol_id' => $panol->id, 'clave_normalizada' => $key],
            ['nombre_visible' => $category, 'categoria' => $category, 'marca' => 'Marca sintética', 'modelo' => 'Modelo sintético', 'creado_por' => $this->actor->id],
        );
    }

    private function location(Panol $panol, string $name): PanolLocation
    {
        $key = hash('sha256', mb_strtolower($name));

        return PanolLocation::query()->firstOrCreate(
            ['panol_id' => $panol->id, 'clave_normalizada' => $key],
            ['nombre' => $name, 'activo' => true],
        );
    }
}
