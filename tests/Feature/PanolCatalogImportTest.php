<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Panol;
use App\Models\PanolImport;
use App\Models\PanolIncident;
use App\Models\PanolMembership;
use App\Models\PanolStock;
use App\Models\PanolUnit;
use App\Models\Role;
use App\Models\User;
use App\Services\Panol\CatalogImportService;
use App\Services\Panol\CatalogManagementService;
use App\Services\Panol\CirculationService;
use Database\Seeders\DatabaseSeeder;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

class PanolCatalogImportTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private Panol $panol;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Storage::fake('local');
        $role = Role::query()->where('codigo', Role::TECNICO)->firstOrFail();
        $this->actor = User::query()->create([
            'rol_id' => $role->id,
            'name' => 'Técnico Sintético',
            'email' => 'tecnico@example.test',
            'username' => 'tecnico-sintetico',
            'password' => 'Password1234',
            'activo' => true,
            'debe_cambiar_password' => false,
        ]);
        $this->panol = Panol::query()->create(['slug' => 'informatica', 'nombre' => 'Pañol de Informática', 'activo' => true, 'creado_por' => $this->actor->id]);
        PanolMembership::query()->create([
            'panol_id' => $this->panol->id,
            'user_id' => $this->actor->id,
            'puede_consultar' => true,
            'puede_gestionar_catalogo' => true,
            'puede_importar' => true,
            'puede_confirmar_importacion' => true,
            'puede_descargar' => true,
        ]);
    }

    public function test_distinct_institution_codes_keep_two_units_when_serial_is_repeated(): void
    {
        $service = app(CatalogImportService::class);
        $import = $this->preview($service, [
            $this->unitRow('INST-100', '00X9Qa'),
            $this->unitRow('INST-200', '00X9Qa', 'Armario B'),
        ]);
        $this->assertSame('needs_review', $import->estado);
        $this->assertSame(0, PanolUnit::query()->where('panol_id', $this->panol->id)->count());

        foreach ($import->rows as $row) {
            $service->resolve($import->fresh(), $row->fresh(), 'acknowledge_repeated_serial', $this->actor);
        }
        $this->assertSame('ready', $import->fresh()->estado);
        $this->assertSame('confirmed', $service->confirm($import->fresh(), $this->actor)['status']);

        $units = PanolUnit::query()->where('panol_id', $this->panol->id)->orderBy('codigo_instituto')->get();
        $this->assertCount(2, $units);
        $this->assertSame(['INST-100', 'INST-200'], $units->pluck('codigo_instituto')->all());
        $this->assertSame(['00X9Qa', '00X9Qa'], $units->pluck('serial')->all());
        $this->assertNotSame($units[0]->identidad_origen, $units[1]->identidad_origen);
    }

    public function test_material_rename_survives_reimport_without_creating_duplicate_inventory(): void
    {
        $imports = app(CatalogImportService::class);
        $row = $this->unitRow('00001234', 'SN-REIMPORT-1');
        $firstImport = $this->preview($imports, [$row]);
        $this->assertSame('ready', $firstImport->estado);
        $this->assertSame('confirmed', $imports->confirm($firstImport, $this->actor)['status']);

        $unit = PanolUnit::query()->where('panol_id', $this->panol->id)->firstOrFail();
        $sourceIdentity = $unit->identidad_origen;
        $materialKey = $unit->material->clave_normalizada;
        $rename = app(CatalogManagementService::class)->preview(
            $this->panol,
            $this->actor,
            'renombrar',
            [['type' => 'unit', 'id' => $unit->id]],
            ['nombre_visible' => 'Kit audiovisual renombrado'],
            'Ajuste sintético de nombre visible.',
        );
        $this->assertSame('confirmed', app(CatalogManagementService::class)->confirm($this->panol, $rename, $this->actor)['status']);

        $secondImport = $this->preview($imports, [$row]);
        $this->assertSame('ready', $secondImport->estado);
        $this->assertSame('confirmed', $imports->confirm($secondImport, $this->actor)['status']);
        $unit->refresh()->load('material');

        $this->assertSame(1, PanolUnit::query()->where('panol_id', $this->panol->id)->count());
        $this->assertSame($sourceIdentity, $unit->identidad_origen);
        $this->assertSame($materialKey, $unit->material->clave_normalizada);
        $this->assertSame('Kit audiovisual renombrado', $unit->material->nombre_visible);
        $this->assertDatabaseHas('bitacora', ['correlation_id' => $rename->uuid, 'panol_id' => $this->panol->id, 'accion' => 'renombrar_material_panol']);
    }

    public function test_serial_only_collision_remains_pending_and_cannot_merge_units(): void
    {
        $service = app(CatalogImportService::class);
        $import = $this->preview($service, [
            $this->unitRow('', 'COLLISION-7'),
            $this->unitRow('', 'COLLISION-7', 'Armario B'),
        ]);

        $this->assertSame('match_pending', $import->rows[0]->resultado);
        $this->assertNull($import->rows[0]->clave_fila);
        $this->expectException(DomainException::class);
        $service->resolve($import, $import->rows[0], 'confirm_distinct_units', $this->actor);
    }

    public function test_unique_institutional_match_waits_for_an_operator_decision(): void
    {
        $asset = $this->asset('INST-500', 'ASSET-SERIAL-5');
        $service = app(CatalogImportService::class);
        $import = $this->preview($service, [$this->unitRow('INST-500', 'ASSET-SERIAL-5')]);
        $row = $import->rows->first();

        $this->assertSame('needs_review', $import->estado);
        $this->assertSame('review', $row->resultado);
        $this->assertSame([], PanolUnit::query()->where('panol_id', $this->panol->id)->get()->all());
        $service->resolve($import, $row, 'link_asset', $this->actor, $asset->id);
        $this->assertSame('ready', $import->fresh()->estado);
        $service->confirm($import->fresh(), $this->actor);
        $this->assertDatabaseHas('panol_unidades', [
            'panol_id' => $this->panol->id,
            'activo_institucional_id' => $asset->id,
            'disponibilidad' => 'no_disponible',
        ]);
    }

    public function test_equivalent_resubmission_is_idempotent_and_preserves_identifier_casing(): void
    {
        $service = app(CatalogImportService::class);
        $first = $this->preview($service, [$this->unitRow('', '00X9Qa')]);
        $this->assertSame('confirmed', $service->confirm($first, $this->actor)['status']);
        $this->assertTrue($service->confirm($first->fresh(), $this->actor)['idempotent']);

        $second = $this->preview($service, [$this->unitRow('', '00x9qa')]);
        $this->assertSame('ready', $second->estado);
        $this->assertSame('confirmed', $service->confirm($second, $this->actor)['status']);
        $this->assertSame(1, PanolUnit::query()->where('panol_id', $this->panol->id)->count());
        $this->assertSame('00X9Qa', PanolUnit::query()->where('panol_id', $this->panol->id)->value('serial'));
    }

    public function test_reexport_casing_with_an_operational_change_stays_in_review_and_keeps_original_serial(): void
    {
        $service = app(CatalogImportService::class);
        $first = $this->preview($service, [$this->unitRow('', '00X9Qa')]);
        $service->confirm($first, $this->actor);
        $changed = $this->unitRow('', '00x9qa');
        $changed['Comentario'] = 'Comentario sintético actualizado';
        $second = $this->preview($service, [$changed]);
        $this->assertSame('needs_review', $second->estado);
        $service->resolve($second, $second->rows->first(), 'approve_unit_update', $this->actor);
        $service->confirm($second->fresh(), $this->actor);

        $unit = PanolUnit::query()->where('panol_id', $this->panol->id)->firstOrFail();
        $this->assertSame('00X9Qa', $unit->serial);
        $this->assertSame('Comentario sintético actualizado', $unit->comentario);
    }

    public function test_shared_asset_candidate_cannot_be_selected_for_two_rows_in_one_batch(): void
    {
        $asset = $this->asset('ASSET-OTHER-500', 'SHARED-SERIAL-5');
        $service = app(CatalogImportService::class);
        $import = $this->preview($service, [
            $this->unitRow('INST-801', 'SHARED-SERIAL-5'),
            $this->unitRow('INST-802', 'SHARED-SERIAL-5', 'Bodega 2'),
        ]);
        foreach ($import->rows as $row) {
            $service->resolve($import->fresh(), $row->fresh(), 'acknowledge_repeated_serial', $this->actor);
        }
        $first = $import->rows()->where('fila', 2)->firstOrFail();
        $second = $import->rows()->where('fila', 3)->firstOrFail();
        $service->resolve($import, $first, 'link_asset', $this->actor, $asset->id);

        try {
            $service->resolve($import->fresh(), $second, 'link_asset', $this->actor, $asset->id);
            $this->fail('El mismo activo no debe vincularse a dos unidades del lote.');
        } catch (DomainException $exception) {
            $this->assertSame('Ese activo ya está seleccionado en otra fila de este lote.', $exception->getMessage());
        }
        $service->resolve($import->fresh(), $second, 'not_same_asset', $this->actor);
        $this->assertSame('ready', $import->fresh()->estado);
        $service->confirm($import->fresh(), $this->actor);

        $this->assertSame(1, PanolUnit::query()->where('panol_id', $this->panol->id)->where('activo_institucional_id', $asset->id)->count());
        $this->assertSame(2, PanolUnit::query()->where('panol_id', $this->panol->id)->count());
    }

    public function test_changed_stock_requires_review_and_explicitly_preserves_current_balance(): void
    {
        $service = app(CatalogImportService::class);
        $rows = [$this->unitRow('', '', 'Bodega 1', 'Teclado')];
        $first = $this->preview($service, $rows);
        $this->assertSame('ready', $first->estado);
        $this->assertSame(0, PanolStock::query()->where('panol_id', $this->panol->id)->count());
        $service->confirm($first, $this->actor);
        $stock = PanolStock::query()->where('panol_id', $this->panol->id)->firstOrFail();
        $stock->forceFill(['cantidad' => 7, 'disponibilidad' => 'no_disponible'])->save();

        $second = $this->preview($service, $rows);
        $this->assertSame('needs_review', $second->estado);
        $service->resolve($second, $second->rows->first(), 'preserve_existing_stock', $this->actor);
        $this->assertSame('ready', $second->fresh()->estado);
        $service->confirm($second->fresh(), $this->actor);

        $this->assertSame(7, $stock->fresh()->cantidad);
        $this->assertSame('no_disponible', $stock->fresh()->disponibilidad);
    }

    public function test_unit_update_approval_expires_after_another_import_changes_the_unit(): void
    {
        $service = app(CatalogImportService::class);
        $identity = $this->unitRow('INST-REVISION-1', 'SERIAL-REVISION-1');
        $service->confirm($this->preview($service, [$identity]), $this->actor);

        $firstChange = $identity;
        $firstChange['Comentario'] = 'Corrección sintética A';
        $first = $this->preview($service, [$firstChange]);
        $this->assertSame('needs_review', $first->estado);
        $service->resolve($first->fresh(), $first->rows->first(), 'approve_unit_update', $this->actor);
        $this->assertSame('ready', $first->fresh()->estado);

        $secondChange = $identity;
        $secondChange['Comentario'] = 'Corrección sintética B';
        $second = $this->preview($service, [$secondChange]);
        $this->assertSame('needs_review', $second->estado);
        $service->resolve($second->fresh(), $second->rows->first(), 'approve_unit_update', $this->actor);
        $this->assertSame('confirmed', $service->confirm($second->fresh(), $this->actor)['status']);

        $this->assertSame('needs_review', $service->confirm($first->fresh(), $this->actor)['status']);
        $this->assertSame('needs_review', $first->fresh()->estado);
        $this->assertSame('Corrección sintética B', PanolUnit::query()->where('panol_id', $this->panol->id)->value('comentario'));
    }

    public function test_in_use_material_is_not_marked_available(): void
    {
        $productId = DB::table('productos')->insertGetId([
            'categoria_id' => DB::table('categorias')->value('id'),
            'codigo_interno' => 'PRODUCTO-SINTETICO-1',
            'numero_parte' => 'PARTE-SINTETICA-1',
            'nombre' => 'Existencia institucional sintética',
            'costo_neto_actual' => 1000,
            'activo' => true,
            'creado_por' => $this->actor->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $bodegaId = DB::table('ubicaciones')->where('codigo', 'BOD-MAIPU')->value('id');
        DB::table('existencias')->insert([
            'producto_id' => $productId,
            'bodega_id' => $bodegaId,
            'cantidad' => 9,
            'stock_minimo' => 2,
            'version' => 4,
            'activo' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $service = app(CatalogImportService::class);
        $import = $this->preview($service, [$this->unitRow('', '', 'Bodega 1', 'Teclado', 'En uso')]);
        $service->confirm($import, $this->actor);

        $stock = PanolStock::query()->where('panol_id', $this->panol->id)->firstOrFail();
        $this->assertSame('no_disponible', $stock->disponibilidad);
        $this->assertSame('En uso', $stock->conditions()->value('estado_material'));
        $this->assertDatabaseHas('existencias', ['producto_id' => $productId, 'cantidad' => 9, 'stock_minimo' => 2, 'version' => 4]);
    }

    public function test_excel_correction_during_open_loan_does_not_restore_unit_availability(): void
    {
        $this->grantCirculationAccess();
        $imports = app(CatalogImportService::class);
        $circulation = app(CirculationService::class);
        $initial = $this->preview($imports, [$this->unitRow('UNIT-LOAN-CORRECTION', 'SERIAL-LOAN-CORRECTION')]);
        $imports->confirm($initial, $this->actor);
        $unit = PanolUnit::query()->where('panol_id', $this->panol->id)->firstOrFail();
        $student = $circulation->registerStudent($this->panol, $this->actor, '11.111.111-1', 'Andrea Fuentes Soto');
        $loan = $circulation->checkout($this->panol, $student, $this->actor, '2026-12-30T18:00', (string) Str::uuid(), [['tipo' => 'unidad', 'id' => $unit->id]]);

        $correction = $this->unitRow('UNIT-LOAN-CORRECTION', 'SERIAL-LOAN-CORRECTION');
        $correction['Comentario'] = 'Corrección sintética durante préstamo';
        $import = $this->preview($imports, [$correction]);
        $imports->resolve($import, $import->rows->first(), 'approve_unit_update', $this->actor);
        $this->assertSame('confirmed', $imports->confirm($import->fresh(), $this->actor)['status']);
        $this->assertSame('Corrección sintética durante préstamo', $unit->fresh()->comentario);
        $this->assertFalse($circulation->unitAvailable($unit->fresh()));

        $circulation->returnLoan($this->panol, $loan, $this->actor, (string) Str::uuid(), 'utilizable');
        $this->assertTrue($circulation->unitAvailable($unit->fresh()));
    }

    public function test_excel_correction_during_quarantine_does_not_release_incident(): void
    {
        $this->grantCirculationAccess();
        $imports = app(CatalogImportService::class);
        $circulation = app(CirculationService::class);
        $initial = $this->preview($imports, [$this->unitRow('UNIT-QUARANTINE-CORRECTION', 'SERIAL-QUARANTINE-CORRECTION')]);
        $imports->confirm($initial, $this->actor);
        $unit = PanolUnit::query()->where('panol_id', $this->panol->id)->firstOrFail();
        $student = $circulation->registerStudent($this->panol, $this->actor, '11.111.111-1', 'Andrea Fuentes Soto');
        $loan = $circulation->checkout($this->panol, $student, $this->actor, '2026-12-30T18:00', (string) Str::uuid(), [['tipo' => 'unidad', 'id' => $unit->id]]);
        $circulation->returnLoan($this->panol, $loan, $this->actor, (string) Str::uuid(), 'incidencia', 'Daño sintético pendiente.');

        $correction = $this->unitRow('UNIT-QUARANTINE-CORRECTION', 'SERIAL-QUARANTINE-CORRECTION');
        $correction['Comentario'] = 'Corrección sintética durante cuarentena';
        $import = $this->preview($imports, [$correction]);
        $imports->resolve($import, $import->rows->first(), 'approve_unit_update', $this->actor);
        $this->assertSame('confirmed', $imports->confirm($import->fresh(), $this->actor)['status']);
        $this->assertFalse($circulation->unitAvailable($unit->fresh()));

        $incident = PanolIncident::query()->firstOrFail();
        $circulation->resolveIncident($this->panol, $incident, $this->actor, 'Revisión sintética completada.', true);
        $this->assertTrue($circulation->unitAvailable($unit->fresh()));
    }

    public function test_superadmin_without_membership_cannot_bypass_panol_authorization(): void
    {
        $role = Role::query()->where('codigo', Role::SUPERADMIN)->firstOrFail();
        $admin = User::query()->create([
            'rol_id' => $role->id,
            'name' => 'Admin sin membresía',
            'email' => 'admin@example.test',
            'username' => 'admin-sin-membresia',
            'password' => 'Password1234',
            'activo' => true,
            'debe_cambiar_password' => false,
        ]);

        $this->actingAs($admin)->get(route('panoles.catalog', $this->panol))->assertForbidden();
    }

    public function test_member_can_open_catalog_and_review_the_quantity_proposal(): void
    {
        $this->actingAs($this->actor)
            ->get(route('panoles.index'))
            ->assertRedirect(route('panoles.catalog', $this->panol));

        $this->actingAs($this->actor)
            ->get(route('panoles.catalog', $this->panol))
            ->assertOk()
            ->assertSee('Pañol de Informática')
            ->assertSee('Catálogo de Pañol');

        $unitImport = $this->preview(app(CatalogImportService::class), [$this->unitRow('INST-HTTP-1', 'SERIAL-HTTP-1')]);
        app(CatalogImportService::class)->confirm($unitImport, $this->actor);

        $this->actingAs($this->actor)
            ->get(route('panoles.catalog', $this->panol))
            ->assertOk()
            ->assertSee('INST-HTTP-1')
            ->assertSee('SERIAL-HTTP-1')
            ->assertSee('Ver detalle de Computador')
            ->assertSee('aria-label="Ruta de navegación"', false)
            ->assertSee('Materiales del pañol');

        $import = $this->preview(app(CatalogImportService::class), [
            $this->unitRow('', '', 'Bodega 1', 'Teclado'),
            $this->unitRow('', '', 'Bodega 1', 'Teclado'),
        ]);
        $this->actingAs($this->actor)
            ->get(route('panoles.imports.index', $this->panol))
            ->assertOk()
            ->assertSee('Importaciones recientes')
            ->assertSee('Preparar vista previa');

        $this->actingAs($this->actor)
            ->get(route('panoles.imports.show', [$this->panol, $import->uuid]))
            ->assertOk()
            ->assertSee('2 unidades agrupadas')
            ->assertSee('Bodega 1')
            ->assertSee('Origen:')
            ->assertSee('Sintetico · fila 2')
            ->assertSee('Sintetico · fila 3');

        $this->assertSame('confirmed', app(CatalogImportService::class)->confirm($import, $this->actor)['status']);
        $this->actingAs($this->actor)
            ->get(route('panoles.imports.show', [$this->panol, $import->uuid]))
            ->assertOk()
            ->assertSee('Carga confirmada')
            ->assertSee('Resultado confirmado y persistido')
            ->assertDontSee('Confirmar carga inicial');

        $blocked = $this->preview(app(CatalogImportService::class), [$this->unitRow('', '', '', '')]);
        $this->assertSame('blocked', $blocked->estado);
        $this->actingAs($this->actor)
            ->get(route('panoles.imports.show', [$this->panol, $blocked->uuid]))
            ->assertOk()
            ->assertSee('Bloqueante')
            ->assertSee('Confirmación no disponible')
            ->assertSee('Falta la ubicación física.');
    }

    public function test_catalog_keeps_a_mixed_stock_state_breakdown_accessible(): void
    {
        $service = app(CatalogImportService::class);
        $import = $this->preview($service, [
            $this->unitRow('', '', 'Bodega 1', 'Cable de red', 'Operativo'),
            $this->unitRow('', '', 'Bodega 1', 'Cable de red', 'En revisión'),
        ]);
        $service->confirm($import, $this->actor);

        $this->actingAs($this->actor)
            ->get(route('panoles.catalog', $this->panol))
            ->assertOk()
            ->assertSee('Varios estados')
            ->assertSee('Ver detalle de Cable de red')
            ->assertSee('data-status-detail="1 × En revisión · 1 × Operativo"', false);
    }

    public function test_resolving_a_row_after_confirmation_is_rejected(): void
    {
        $service = app(CatalogImportService::class);
        $import = $this->preview($service, [$this->unitRow('INST-700', '')]);
        $service->confirm($import, $this->actor);
        $row = $import->rows->first();

        try {
            $service->resolve($import->fresh(), $row, 'confirm_numeric_identifier', $this->actor);
            $this->fail('La importación confirmada no debe aceptar una resolución tardía.');
        } catch (DomainException $exception) {
            $this->assertSame('La importación ya fue confirmada.', $exception->getMessage());
        }
        $this->assertSame('confirmed', $import->fresh()->estado);
    }

    public function test_import_confirmation_rechecks_archived_panol_before_applying_rows(): void
    {
        $service = app(CatalogImportService::class);
        $import = $this->preview($service, [$this->unitRow('00001234', 'SERIAL-ARCHIVE')]);
        $this->assertSame('ready', $import->estado);
        Panol::query()->whereKey($this->panol->id)->update(['activo' => false]);
        try {
            $service->confirm($import, $this->actor);
            $this->fail('Un pañol archivado no admite confirmaciones.');
        } catch (AuthorizationException) {
            $this->assertDatabaseCount('panol_unidades', 0);
            $this->assertSame('ready', $import->fresh()->estado);
        }
    }

    private function preview(CatalogImportService $service, array $rows): PanolImport
    {
        $path = $this->workbook($rows);
        try {
            $file = UploadedFile::fake()->createWithContent('catalogo-sintetico.xlsx', file_get_contents($path));
        } finally {
            @unlink($path);
        }

        return $service->preview($this->panol, $file, $this->actor);
    }

    private function grantCirculationAccess(): void
    {
        PanolMembership::query()->where('panol_id', $this->panol->id)->where('user_id', $this->actor->id)
            ->update(['puede_operar_prestamos' => true, 'puede_resolver_incidencias' => true]);
    }

    private function unitRow(string $code, string $serial, string $location = 'Bodega 1', string $category = 'Computador', string $state = 'Operativo'): array
    {
        return [
            'Bodega' => $location,
            'Codigo Instituto' => $code,
            'Categoria' => $category,
            'Marca' => 'Marca sintética',
            'Modelo' => $category === 'Teclado' ? 'Modelo sintético K' : 'Modelo sintético C',
            'Serial' => $serial,
            'Estado' => $state,
            'Comentario' => 'Fixture de prueba',
        ];
    }

    private function asset(string $code, string $serial): Asset
    {
        return Asset::query()->create([
            'sede_id' => DB::table('sedes')->value('id'),
            'tipo_activo_id' => DB::table('tipos_activo')->where('codigo', 'notebook')->value('id'),
            'estado_activo_id' => DB::table('estados_activo')->where('codigo', 'operativo')->value('id'),
            'uso' => 'administrativo',
            'ubicacion_actual_id' => DB::table('ubicaciones')->where('tipo', 'bodega')->value('id'),
            'activo_fijo' => $code,
            'numero_serie' => $serial,
            'marca' => 'Marca sintética',
            'modelo' => 'Modelo sintético C',
            'costo_neto_actual' => 300000,
            'creado_por' => $this->actor->id,
        ]);
    }

    private function workbook(array $rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'panol-fixture-');
        $zip = new ZipArchive;
        $this->assertSame(true, $zip->open($path, ZipArchive::OVERWRITE));
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Sintetico" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
        $headers = ['Bodega', 'Codigo Instituto', 'Categoria', 'Marca', 'Modelo', 'Serial', 'Estado', 'Comentario'];
        $xmlRows = [];
        foreach ([$headers, ...array_values($rows)] as $rowNumber => $values) {
            $cells = [];
            foreach (array_values($values) as $column => $value) {
                $reference = chr(ord('A') + $column).($rowNumber + 1);
                $escaped = htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
                $cells[] = '<c r="'.$reference.'" t="inlineStr"><is><t>'.$escaped.'</t></is></c>';
            }
            $xmlRows[] = '<row r="'.($rowNumber + 1).'">'.implode('', $cells).'</row>';
        }
        $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.implode('', $xmlRows).'</sheetData></worksheet>');
        $zip->close();

        return $path;
    }
}
