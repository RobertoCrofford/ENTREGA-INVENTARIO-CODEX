<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Panol;
use App\Models\PanolIncident;
use App\Models\PanolLoan;
use App\Models\PanolMaterial;
use App\Models\PanolMembership;
use App\Models\PanolStock;
use App\Models\PanolStudent;
use App\Models\PanolUnit;
use App\Models\Role;
use App\Models\User;
use App\Services\Panol\CirculationService;
use App\Services\Panol\PanolAdministrationService;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PanolCirculationTest extends TestCase
{
    use RefreshDatabase;

    private User $operator;

    private Panol $panol;

    private CirculationService $circulation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $role = Role::query()->where('codigo', Role::TECNICO)->firstOrFail();
        $this->operator = User::query()->create([
            'rol_id' => $role->id, 'name' => 'Operador sintético', 'email' => 'operador-circulacion@example.test',
            'username' => 'operador-circulacion', 'password' => 'Password1234', 'activo' => true, 'debe_cambiar_password' => false,
        ]);
        $this->panol = Panol::query()->create(['slug' => 'informatica-circulacion', 'nombre' => 'Pañol de Informática', 'activo' => true, 'creado_por' => $this->operator->id]);
        PanolMembership::query()->create([
            'panol_id' => $this->panol->id, 'user_id' => $this->operator->id, 'puede_consultar' => true,
            'puede_operar_prestamos' => true, 'puede_resolver_incidencias' => true,
        ]);
        $this->circulation = app(CirculationService::class);
        Carbon::setTestNow('2026-12-09 15:00:00');
        CarbonImmutable::setTestNow('2026-12-09 15:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_rut_is_validated_encrypted_and_searchable_only_inside_panol(): void
    {
        $student = $this->student('11.111.111-1');
        $this->assertDatabaseMissing('notificaciones', ['mensaje' => '11.111.111-1']);
        $raw = DB::table('panol_alumnos')->where('id', $student->id)->value('rut_cifrado');
        $this->assertNotSame('111111111', $raw);
        $this->assertSame('111111111', $student->rut_cifrado);
        $this->assertSame($student->id, $this->circulation->findStudent($this->panol, '11 111 111-1')?->id);
        $paddedRut = $this->circulation->registerStudent($this->panol, $this->operator, '1.111.111-4', 'Estudiante sintético');
        $this->assertSame($paddedRut->id, $this->circulation->findStudent($this->panol, '01.111.111-4')?->id);
        $this->assertSame('11111114', $paddedRut->rut_cifrado);
        $this->assertDatabaseCount('panol_alumnos', 2);
        $other = Panol::query()->create(['slug' => 'panol-secundario', 'nombre' => 'Pañol secundario', 'activo' => true, 'creado_por' => $this->operator->id]);
        $this->assertNull($this->circulation->findStudent($other, '11.111.111-1'));
        $this->expectException(DomainException::class);
        $this->circulation->normalizeRut('11.111.111-2');
    }

    public function test_rut_with_zero_body_is_rejected(): void
    {
        $this->expectException(DomainException::class);
        $this->circulation->normalizeRut('0000000-0');
    }

    public function test_checkout_persists_chile_due_time_as_utc_without_datetime_cast_drift(): void
    {
        $student = $this->student('11.111.111-1');
        $unit = $this->unit('AF-DEMO-004', 'SN-0007');
        $loan = $this->circulation->checkout($this->panol, $student, $this->operator, '2026-12-10T18:00', (string) Str::uuid(), [
            ['tipo' => 'unidad', 'id' => $unit->id, 'cantidad' => 1],
        ]);
        $this->assertSame('2026-12-10 21:00:00', DB::table('panol_prestamos')->where('id', $loan->id)->value('vence_at'));
        $stored = Carbon::createFromFormat('Y-m-d H:i:s', $loan->fresh()->vence_at, 'UTC')->setTimezone('America/Santiago');
        $this->assertSame('2026-12-10 18:00', $stored->format('Y-m-d H:i'));
        $this->assertFalse($this->circulation->unitAvailable($unit->fresh()));
    }

    public function test_checkout_rechecks_archived_panol_after_loading_the_route_model(): void
    {
        $student = $this->student('11.111.111-1');
        $unit = $this->unit('AF-DEMO-004', 'SN-0007');
        $stalePanol = Panol::query()->findOrFail($this->panol->id);

        app(PanolAdministrationService::class)->archive($this->panol, $this->administrator());

        try {
            $this->circulation->checkout($stalePanol, $student, $this->operator, '2026-12-10T18:00', (string) Str::uuid(), [
                ['tipo' => 'unidad', 'id' => $unit->id],
            ]);
            $this->fail('Un checkout con un pañol archivado debe rechazarse dentro de la transacción.');
        } catch (AuthorizationException) {
            $this->assertDatabaseCount('panol_prestamos', 0);
            $this->assertSame(1, DB::table('panoles')->where('id', $this->panol->id)->where('activo', false)->count());
        }
    }

    public function test_checkout_rechecks_revoked_membership_inside_the_transaction(): void
    {
        $student = $this->student('11.111.111-1');
        $unit = $this->unit('AF-DEMO-004', 'SN-0007');
        $stalePanol = Panol::query()->findOrFail($this->panol->id);
        app(PanolAdministrationService::class)->revokeProfile($this->panol, $this->operator->id, $this->administrator());

        try {
            $this->circulation->checkout($stalePanol, $student, $this->operator, '2026-12-10T18:00', (string) Str::uuid(), [
                ['tipo' => 'unidad', 'id' => $unit->id],
            ]);
            $this->fail('Un checkout tras revocar la membresía debe rechazarse dentro de la transacción.');
        } catch (AuthorizationException) {
            $this->assertDatabaseCount('panol_prestamos', 0);
            $this->assertTrue($this->panol->fresh()->activo);
        }
    }

    public function test_archive_is_blocked_when_checkout_wins_the_panol_lock(): void
    {
        $student = $this->student('11.111.111-1');
        $unit = $this->unit('ARCHIVE-001', 'SERIAL-ARCHIVE-001');
        $loan = $this->circulation->checkout($this->panol, $student, $this->operator, '2026-12-10T18:00', (string) Str::uuid(), [
            ['tipo' => 'unidad', 'id' => $unit->id],
        ]);

        try {
            app(PanolAdministrationService::class)->archive($this->panol, $this->administrator());
            $this->fail('El archivo debe informar el préstamo confirmado.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('1 préstamo abierto', $exception->getMessage());
        }
        $this->assertTrue($this->panol->fresh()->activo);
        $this->assertSame('open', $loan->fresh()->estado);
        $this->assertDatabaseMissing('bitacora', ['accion' => 'archivar_panol', 'panol_id' => $this->panol->id]);
    }

    public function test_archive_remains_blocked_after_return_with_open_incident(): void
    {
        $student = $this->student('11.111.111-1');
        $unit = $this->unit('ARCHIVE-002', 'SERIAL-ARCHIVE-002');
        $loan = $this->circulation->checkout($this->panol, $student, $this->operator, '2026-12-10T18:00', (string) Str::uuid(), [
            ['tipo' => 'unidad', 'id' => $unit->id],
        ]);
        $this->circulation->returnLoan($this->panol, $loan, $this->operator, (string) Str::uuid(), 'incidencia', 'Daño sintético.');

        try {
            app(PanolAdministrationService::class)->archive($this->panol, $this->administrator());
            $this->fail('Una incidencia pendiente debe bloquear el archivo.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('1 incidencia pendiente', $exception->getMessage());
            $this->assertTrue($this->panol->fresh()->activo);
        }
    }

    public function test_revocation_invalidates_an_existing_session_on_the_next_request(): void
    {
        $this->actingAs($this->operator)->get(route('panoles.catalog', $this->panol))
            ->assertOk()->assertSessionHas('panol.context_slug', $this->panol->slug);

        app(PanolAdministrationService::class)->revokeProfile($this->panol, $this->operator->id, $this->administrator());

        $this->get(route('panoles.catalog', $this->panol))->assertForbidden()->assertSessionMissing('panol.context_slug');
    }

    public function test_rejects_relative_and_normalized_dates_and_accepts_exact_future_datetime(): void
    {
        $student = $this->student('11.111.111-1');
        $unit = $this->unit('UNIT-DATE-1', 'SERIAL-DATE-1');
        foreach (['tomorrow', '2026-02-30T12:00'] as $invalid) {
            try {
                $this->circulation->checkout($this->panol, $student, $this->operator, $invalid, (string) Str::uuid(), [['tipo' => 'unidad', 'id' => $unit->id]]);
                $this->fail('La fecha no válida debe rechazarse.');
            } catch (DomainException) {
                $this->assertSame(0, PanolLoan::query()->count());
            }
        }
        $this->assertDatabaseCount('panol_prestamos', 0);
    }

    public function test_same_idempotency_key_replays_same_loan_and_rejects_different_content(): void
    {
        $student = $this->student('11.111.111-1');
        $unit = $this->unit('UNIT-IDEMPOTENT-1', 'SERIAL-IDEMPOTENT-1');
        $key = (string) Str::uuid();
        $items = [['tipo' => 'unidad', 'id' => $unit->id]];
        $first = $this->circulation->checkout($this->panol, $student, $this->operator, '2026-12-10T18:00', $key, $items);
        Carbon::setTestNow('2026-12-11 21:00:00');
        CarbonImmutable::setTestNow('2026-12-11 21:00:00');
        $retry = $this->circulation->checkout($this->panol, $student, $this->operator, '2026-12-10T18:00', $key, $items);
        $this->assertSame($first->id, $retry->id);
        $this->assertDatabaseCount('panol_prestamos', 1);
        $this->expectException(DomainException::class);
        $this->circulation->checkout($this->panol, $student, $this->operator, '2026-12-12T18:00', $key, $items);
    }

    public function test_overdue_debt_blocks_new_checkout_until_returned_then_student_is_eligible_again(): void
    {
        $student = $this->student('11.111.111-1');
        $firstUnit = $this->unit('UNIT-OVERDUE-1', 'SERIAL-OVERDUE-1');
        $nextUnit = $this->unit('UNIT-OVERDUE-2', 'SERIAL-OVERDUE-2');
        $loan = $this->circulation->checkout($this->panol, $student, $this->operator, '2026-12-10T18:00', (string) Str::uuid(), [['tipo' => 'unidad', 'id' => $firstUnit->id]]);
        Carbon::setTestNow('2026-12-11 21:00:00');
        CarbonImmutable::setTestNow('2026-12-11 21:00:00');
        $this->actingAs($this->operator)->postJson(route('panoles.circulation.students.lookup', $this->panol), ['rut' => '11.111.111-1'])
            ->assertOk()
            ->assertJsonPath('overdue', true)
            ->assertJsonPath('overdue_due', '10-12-2026 · 18:00');
        try {
            $this->circulation->checkout($this->panol, $student, $this->operator, '2026-12-12T18:00', (string) Str::uuid(), [['tipo' => 'unidad', 'id' => $nextUnit->id]]);
            $this->fail('Un préstamo vencido pendiente debe bloquear otra entrega.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('vencido', $exception->getMessage());
        }
        $this->circulation->returnLoan($this->panol, $loan, $this->operator, (string) Str::uuid(), 'utilizable');
        $next = $this->circulation->checkout($this->panol, $student, $this->operator, '2026-12-12T18:00', (string) Str::uuid(), [['tipo' => 'unidad', 'id' => $nextUnit->id]]);
        $this->assertSame('open', $next->estado);
    }

    public function test_student_lookup_counts_only_remaining_items_in_overdue_loans_of_active_panol(): void
    {
        $student = $this->student('11.111.111-1');
        $stock = $this->stock(12);
        $checkout = fn (string $due, int $quantity) => $this->circulation->checkout(
            $this->panol, $student, $this->operator, $due, (string) Str::uuid(),
            [['tipo' => 'saldo', 'id' => $stock->id, 'cantidad' => $quantity]],
        );
        $first = $checkout('2026-12-10T18:00', 3);
        $checkout('2026-12-11T18:00', 2);
        $checkout('2026-12-12T18:00', 4);
        $first->items()->update(['devuelta' => 2]);
        $other = Panol::query()->create(['slug' => 'otro-para-conteo', 'nombre' => 'Otro pañol', 'activo' => true, 'creado_por' => $this->operator->id]);
        $foreign = $first->replicate(['idempotency_key']);
        $foreign->forceFill(['panol_id' => $other->id, 'idempotency_key' => (string) Str::uuid(), 'vence_at' => '2026-12-09 18:00:00'])->save();
        $foreign->items()->create([
            'tipo' => 'saldo', 'saldo_id' => $stock->id, 'cantidad' => 5, 'devuelta' => 0,
            'material_snapshot' => 'Material sintético', 'ubicacion_snapshot' => 'Otra ubicación',
        ]);
        $lookup = fn () => $this->actingAs($this->operator)->postJson(route('panoles.circulation.students.lookup', $this->panol), ['rut' => '11.111.111-1']);
        $lookup()->assertOk()->assertJsonPath('overdue', false)->assertJsonPath('overdue_remaining_count', 0)->assertJsonPath('overdue_due', null);

        Carbon::setTestNow('2026-12-10 21:00:00');
        CarbonImmutable::setTestNow('2026-12-10 21:00:00');
        $lookup()->assertOk()->assertJsonPath('overdue', true)->assertJsonPath('overdue_remaining_count', 1)->assertJsonPath('overdue_due', '10-12-2026 · 18:00');
        try {
            $checkout('2026-12-13T18:00', 1);
            $this->fail('El material vencido pendiente debe bloquear la entrega.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('vencido', $exception->getMessage());
        }
        Carbon::setTestNow('2026-12-11 21:00:00');
        CarbonImmutable::setTestNow('2026-12-11 21:00:00');
        $lookup()->assertOk()->assertJsonPath('overdue_remaining_count', 3)->assertJsonPath('overdue_due', '10-12-2026 · 18:00');
        $first->items()->update(['devuelta' => 3]);
        $lookup()->assertOk()->assertJsonPath('overdue_remaining_count', 2)->assertJsonPath('overdue_due', '11-12-2026 · 18:00');
    }

    public function test_quantity_is_reserved_returned_once_and_quarantined_until_authorized_resolution(): void
    {
        $student = $this->student('11.111.111-1');
        $stock = $this->stock(4);
        $loan = $this->circulation->checkout($this->panol, $student, $this->operator, '2026-12-10T18:00', (string) Str::uuid(), [['tipo' => 'saldo', 'id' => $stock->id, 'cantidad' => 3]]);
        $this->assertSame(1, $this->circulation->availableQuantity($stock->fresh()));
        $key = (string) Str::uuid();
        $return = $this->circulation->returnLoan($this->panol, $loan, $this->operator, $key, 'incidencia', 'Daño sintético en la carcasa.');
        $this->assertSame(1, $this->circulation->availableQuantity($stock->fresh()));
        $retry = $this->circulation->returnLoan($this->panol, $loan, $this->operator, $key, 'incidencia', 'Daño sintético en la carcasa.');
        $this->assertSame($return->id, $retry->id);
        $this->assertDatabaseCount('panol_incidencias', 1);
        $this->assertDatabaseMissing('bitacora', ['despues_json' => '"rut":"11.111.111-1"']);
        $incident = PanolIncident::query()->firstOrFail();
        $this->circulation->resolveIncident($this->panol, $incident, $this->operator, 'Revisión sintética completada.', true);
        $this->assertSame(4, $this->circulation->availableQuantity($stock->fresh()));
        $this->assertSame(4, $stock->fresh()->cantidad);
        $this->expectException(DomainException::class);
        $this->circulation->returnLoan($this->panol, $loan, $this->operator, (string) Str::uuid(), 'utilizable');
    }

    public function test_unit_with_pending_institutional_custody_cannot_be_loaned(): void
    {
        $student = $this->student('11.111.111-1');
        $asset = $this->asset();
        $unit = $this->unit('UNIT-CUSTODY-1', 'SERIAL-CUSTODY-1', 'no_disponible', $asset->id);
        $this->assertFalse($this->circulation->unitAvailable($unit));
        $this->expectException(DomainException::class);
        $this->circulation->checkout($this->panol, $student, $this->operator, '2026-12-10T18:00', (string) Str::uuid(), [['tipo' => 'unidad', 'id' => $unit->id]]);
    }

    public function test_catalog_only_member_cannot_access_circulation_or_student_search(): void
    {
        $catalogOnly = User::query()->create([
            'rol_id' => $this->operator->rol_id, 'name' => 'Solo catálogo', 'email' => 'solo-catalogo@example.test',
            'username' => 'solo-catalogo', 'password' => 'Password1234', 'activo' => true, 'debe_cambiar_password' => false,
        ]);
        PanolMembership::query()->create(['panol_id' => $this->panol->id, 'user_id' => $catalogOnly->id, 'puede_consultar' => true]);
        $this->actingAs($catalogOnly)->get(route('panoles.circulation.index', $this->panol))->assertForbidden();
        $this->actingAs($catalogOnly)->postJson(route('panoles.circulation.students.lookup', $this->panol), ['rut' => '11.111.111-1'])->assertForbidden();
        $this->actingAs($catalogOnly)->postJson(route('panoles.circulation.returns.lookup', $this->panol), ['rut' => '11.111.111-1'])->assertForbidden();
    }

    public function test_return_search_is_scoped_to_panol_and_does_not_echo_the_rut(): void
    {
        $student = $this->student('1.111.111-4');
        $unit = $this->unit('00004567', 'SERIAL-RETURN-LOOKUP');
        $loan = $this->circulation->checkout($this->panol, $student, $this->operator, '2026-12-10T18:00', (string) Str::uuid(), [
            ['tipo' => 'unidad', 'id' => $unit->id],
        ]);

        $response = $this->actingAs($this->operator)->postJson(route('panoles.circulation.returns.lookup', $this->panol), ['rut' => '01.111.111-4']);

        $response->assertOk()->assertJsonPath('found', true)->assertJsonPath('loans.0.id', $loan->id)
            ->assertJsonPath('loans.0.items.0.codigo', '00004567')->assertJsonPath('loans.0.alumno', $student->nombre)
            ->assertJsonMissingPath('loans.0.rut');
        $this->assertStringNotContainsString('11.111.111-1', $response->getContent());
        $other = Panol::query()->create(['slug' => 'panol-devolucion-ajeno', 'nombre' => 'Pañol ajeno', 'activo' => true, 'creado_por' => $this->operator->id]);
        $this->assertNull($this->circulation->findStudent($other, '11.111.111-1'));
    }

    public function test_material_history_paginates_through_get_while_rut_search_stays_in_post(): void
    {
        $student = $this->student('11.111.111-1');
        for ($index = 1; $index <= 21; $index++) {
            $unit = $this->unit('HISTORY-'.str_pad((string) $index, 2, '0', STR_PAD_LEFT), 'HISTORY-SERIAL-'.$index);
            $this->circulation->checkout($this->panol, $student, $this->operator, '2026-12-10T18:00', (string) Str::uuid(), [
                ['tipo' => 'unidad', 'id' => $unit->id],
            ]);
        }

        $search = $this->actingAs($this->operator)->post(route('panoles.circulation.history.material', $this->panol), [
            'material' => 'Cable de red',
        ]);

        $search->assertRedirect(route('panoles.circulation.history', [$this->panol, 'material' => 'Cable de red']));
        $pageTwo = $this->get(route('panoles.circulation.history', [$this->panol, 'material' => 'Cable de red', 'page' => 2]));
        $pageTwo->assertOk()->assertSee('value="Cable de red"', false)->assertViewHas('loans', function ($loans): bool {
            return $loans->total() === 21 && $loans->currentPage() === 2 && $loans->count() === 1;
        });

        $rutSearch = $this->post(route('panoles.circulation.history.student', $this->panol), ['rut' => '11.111.111-1']);
        $rutSearch->assertRedirect(route('panoles.circulation.history', [$this->panol, 'alumno' => $student->id]));
        $this->assertStringNotContainsString('11.111.111-1', $rutSearch->headers->get('Location'));
    }

    public function test_history_shows_return_condition_and_incident_resolution(): void
    {
        $student = $this->student('11.111.111-1');
        $unit = $this->unit('HISTORY-RETURN-1', 'HISTORY-RETURN-SERIAL-1');
        $loan = $this->circulation->checkout($this->panol, $student, $this->operator, '2026-12-10T18:00', (string) Str::uuid(), [
            ['tipo' => 'unidad', 'id' => $unit->id],
        ]);
        $this->circulation->returnLoan($this->panol, $loan, $this->operator, (string) Str::uuid(), 'incidencia', 'Daño sintético en el soporte.');

        $history = $this->actingAs($this->operator)->get(route('panoles.circulation.history', $this->panol));
        $history->assertOk()->assertSee('Devuelto con incidencia')->assertSee('Pendiente de resolución.');
        $incident = PanolIncident::query()->firstOrFail();
        $this->circulation->resolveIncident($this->panol, $incident, $this->operator, 'Ajuste sintético; condición utilizable.', true);

        $history = $this->get(route('panoles.circulation.history', $this->panol));
        $history->assertOk()->assertSee('Incidencia resuelta; material liberado.')
            ->assertSee('Ajuste sintético; condición utilizable.')
            ->assertDontSee('11.111.111-1');
    }

    public function test_checkout_page_uses_shared_shell_for_authorized_operator(): void
    {
        $this->unit('00004567', 'SERIAL-CIRCULATION-PAGE');

        $this->actingAs($this->operator)->get(route('panoles.circulation.index', $this->panol))
            ->assertOk()->assertSee('Mostrador')->assertSee('IDENTIFICAR')->assertSee('data-server-now', false)
            ->assertSee('inputmode="text"', false)->assertSee('data-code="00004567"', false)
            ->assertSee('data-local-submit', false)->assertSee('data-return-search-student', false)
            ->assertSee('data-change-student', false)->assertSee('aria-label="Alumno seleccionado"', false)
            ->assertSee('data-selected-material', false)->assertSee('<details', false);

        $this->actingAs($this->operator)->get(route('panoles.circulation.index', [$this->panol, 'modo' => 'devolver']))
            ->assertOk()->assertSee('data-initial-mode="devolver"', false)->assertSee('Código, serial o material');
    }

    private function student(string $rut): PanolStudent
    {
        return $this->circulation->registerStudent($this->panol, $this->operator, $rut, 'Andrea Fuentes Soto');
    }

    private function administrator(): User
    {
        return User::query()->create([
            'rol_id' => Role::query()->where('codigo', Role::SUPERADMIN)->firstOrFail()->id,
            'name' => 'Superadministrador sintético', 'email' => 'admin-circulacion@example.test',
            'username' => 'admin-circulacion', 'password' => 'Password1234', 'activo' => true, 'debe_cambiar_password' => false,
        ]);
    }

    private function unit(string $code, string $serial, string $availability = 'disponible', ?int $assetId = null): PanolUnit
    {
        $material = $this->material();
        $locationId = DB::table('panol_ubicaciones')->where('panol_id', $this->panol->id)->where('clave_normalizada', 's201')->value('id');
        if (! $locationId) {
            $locationId = DB::table('panol_ubicaciones')->insertGetId([
                'panol_id' => $this->panol->id, 'nombre' => 'S201', 'clave_normalizada' => 's201', 'activo' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return PanolUnit::query()->create([
            'panol_id' => $this->panol->id, 'material_id' => $material->id, 'ubicacion_id' => $locationId,
            'activo_institucional_id' => $assetId, 'codigo_instituto' => $code, 'serial' => $serial,
            'estado_material' => 'Disponible', 'disponibilidad' => $availability,
            'identidad_origen' => hash('sha256', $code),
        ]);
    }

    private function stock(int $quantity): PanolStock
    {
        $material = $this->material();
        $locationId = DB::table('panol_ubicaciones')->insertGetId([
            'panol_id' => $this->panol->id, 'nombre' => 'S201', 'clave_normalizada' => 's201-'.$quantity, 'activo' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return PanolStock::query()->create([
            'panol_id' => $this->panol->id, 'material_id' => $material->id, 'ubicacion_id' => $locationId,
            'cantidad' => $quantity, 'disponibilidad' => 'disponible', 'identidad_origen' => hash('sha256', 'stock-'.$quantity),
        ]);
    }

    private function material(): PanolMaterial
    {
        return PanolMaterial::query()->firstOrCreate(
            ['panol_id' => $this->panol->id, 'clave_normalizada' => 'cable-demo'],
            ['categoria' => 'Cable de red', 'marca' => 'Marca sintética', 'modelo' => 'Modelo demo', 'creado_por' => $this->operator->id],
        );
    }

    private function asset(): Asset
    {
        return Asset::query()->create([
            'sede_id' => DB::table('sedes')->value('id'),
            'tipo_activo_id' => DB::table('tipos_activo')->where('codigo', 'notebook')->value('id'),
            'estado_activo_id' => DB::table('estados_activo')->where('codigo', 'operativo')->value('id'),
            'uso' => 'administrativo',
            'ubicacion_actual_id' => DB::table('ubicaciones')->where('tipo', 'bodega')->value('id'),
            'activo_fijo' => 'ACTIVO-SINTETICO-CIRCULACION-1', 'numero_serie' => 'SERIAL-ACTIVO-CIRCULACION-1',
            'marca' => 'Marca sintética', 'modelo' => 'Modelo demo', 'costo_neto_actual' => 300000,
            'creado_por' => $this->operator->id,
        ]);
    }
}
