<?php

namespace Tests\Feature;

use App\Models\Panol;
use App\Models\PanolMembership;
use App\Models\Role;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Panol\PanolAdministrationService;
use Database\Seeders\DatabaseSeeder;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PanolAdministrationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DatabaseSeeder::class);
        $this->admin = $this->user('admin-panol', Role::SUPERADMIN);
        $this->operator = $this->user('operador-panol', Role::TECNICO);
    }

    public function test_create_assign_update_revoke_and_archive_preserve_audit_without_granting_admin_operation(): void
    {
        $this->actingAs($this->admin)->get(route('panoles.admin.index'))->assertOk()->assertSee('Administración de pañoles');
        $this->post(route('panoles.admin.store'), ['nombre' => 'Informática QA'])->assertRedirect();
        $panol = Panol::query()->where('slug', 'informatica-qa')->firstOrFail();
        $this->assertDatabaseMissing('panol_membresias', ['panol_id' => $panol->id, 'user_id' => $this->admin->id]);

        $this->post(route('panoles.admin.access.assign', $panol), ['user_id' => $this->operator->id, 'perfil' => 'consulta'])->assertRedirect();
        $this->assertDatabaseHas('panol_membresias', ['panol_id' => $panol->id, 'user_id' => $this->operator->id, 'puede_consultar' => true, 'puede_operar_prestamos' => false]);
        $this->get(route('panoles.admin.index', ['panol_id' => $panol->id]))->assertOk()->assertSee('Administrar accesos')->assertSee('Membresías');
        $this->actingAs($this->operator)->get(route('panoles.catalog', $panol))->assertOk();
        $this->get(route('panoles.circulation.index', $panol))->assertForbidden();

        $this->actingAs($this->admin)->post(route('panoles.admin.access.assign', $panol), ['user_id' => $this->operator->id, 'perfil' => 'encargado'])->assertRedirect();
        $this->assertDatabaseHas('panol_membresias', ['panol_id' => $panol->id, 'user_id' => $this->operator->id, 'puede_operar_prestamos' => true]);
        $this->actingAs($this->operator)->get(route('panoles.circulation.index', $panol))->assertOk();

        $this->actingAs($this->admin)->delete(route('panoles.admin.access.revoke', [$panol, $this->operator]))->assertRedirect();
        $this->actingAs($this->operator)->get(route('panoles.catalog', $panol))->assertForbidden();
        $this->actingAs($this->admin)->post(route('panoles.admin.archive', $panol))->assertRedirect();
        $this->assertFalse($panol->fresh()->activo);
        $this->get(route('panoles.admin.index', ['panol_id' => $panol->id]))->assertOk()->assertSee('Archivo de pañol');
        $this->assertSame(5, DB::table('bitacora')->where('panol_id', $panol->id)->count());
        $this->assertSame(0, DB::table('notificaciones')->count());
    }

    public function test_audit_permission_allows_scoped_read_and_never_administration(): void
    {
        $reader = $this->user('lector-bitacora', Role::TECNICO, true);
        $first = Panol::query()->create(['slug' => 'primero', 'nombre' => 'Primero', 'activo' => true, 'creado_por' => $this->admin->id]);
        $second = Panol::query()->create(['slug' => 'segundo', 'nombre' => 'Segundo', 'activo' => false, 'creado_por' => $this->admin->id]);
        $audit = app(AuditService::class);
        $audit->record($this->operator, 'exportar', 'panol_catalogo', null, after: ['filas' => 2, 'rut_cifrado' => 'sintetico'], notify: false, panolId: $first->id);
        $audit->record($this->admin, 'archivar_panol', 'panol', $second->id, notify: false, panolId: $second->id);

        $response = $this->actingAs($reader)->get(route('panoles.admin.index', ['panol_id' => $first->id, 'panel' => 'bitacora']));
        $response->assertOk()->assertSee('Exportación de catálogo')->assertDontSee('Crear pañol')->assertDontSee('sintetico');
        $response->assertViewHas('events', fn ($events) => $events->count() === 1 && (int) $events->first()->panol_id === $first->id);
        $this->post(route('panoles.admin.store'), ['nombre' => 'No permitido'])->assertForbidden();
        $this->delete(route('panoles.admin.access.revoke', [$first, $this->operator]))->assertForbidden();
        $this->post(route('panoles.admin.archive', $first))->assertForbidden();
    }

    public function test_service_rechecks_active_superadmin_and_rejects_access_to_archived_panol(): void
    {
        $service = app(PanolAdministrationService::class);
        $panol = $service->createPanol('Archivo QA', $this->admin);
        $service->archive($panol, $this->admin);
        try {
            $service->assignProfile($panol, $this->operator->id, 'consulta', $this->admin);
            $this->fail('No se deben asignar accesos a un pañol archivado.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('archivado', $exception->getMessage());
        }

        $this->admin->forceFill(['activo' => false])->save();
        $this->expectException(AuthorizationException::class);
        $service->createPanol('No autorizado', $this->admin);
    }

    public function test_superadmin_without_membership_cannot_operate_panol(): void
    {
        $panol = app(PanolAdministrationService::class)->createPanol('Sin membresía', $this->admin);
        $this->actingAs($this->admin)->get(route('panoles.catalog', $panol))->assertForbidden();
        $this->get(route('panoles.circulation.index', $panol))->assertForbidden();
        $this->assertSame(0, PanolMembership::query()->where('panol_id', $panol->id)->count());
    }

    private function user(string $username, string $role, bool $audit = false): User
    {
        return User::query()->create([
            'rol_id' => Role::query()->where('codigo', $role)->firstOrFail()->id,
            'name' => $username, 'email' => $username.'@example.test', 'username' => $username,
            'password' => 'Password1234', 'activo' => true, 'puede_ver_bitacora' => $audit, 'debe_cambiar_password' => false,
        ]);
    }
}
