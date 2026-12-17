<?php

namespace Tests\Feature;

use App\Models\Panol;
use App\Models\PanolLoan;
use App\Models\PanolMembership;
use App\Models\PanolMaterial;
use App\Models\PanolStudent;
use App\Models\PanolUnit;
use App\Models\Role;
use App\Models\User;
use App\Services\Panol\CirculationService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PanolContextAndStudentsTest extends TestCase
{
    use RefreshDatabase;

    private User $operator;

    private Panol $panol;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->operator = $this->user('operador-contexto', Role::TECNICO);
        $this->panol = $this->panol('informatica-contexto');
        $this->membership($this->operator, $this->panol, consultar: true, operar: true);
    }

    public function test_single_access_opens_the_correct_destination_and_multiple_access_remembers_last_valid_panol(): void
    {
        $this->actingAs($this->operator)->get(route('panoles.index'))
            ->assertRedirect(route('panoles.circulation.index', $this->panol));

        $reader = $this->user('consulta-contexto', Role::TECNICO);
        $other = $this->panol('redes-contexto');
        $this->membership($reader, $other, consultar: true);
        $this->actingAs($reader)->get(route('panoles.index'))
            ->assertRedirect(route('panoles.catalog', $other));

        $this->membership($this->operator, $other, consultar: true);
        $this->actingAs($this->operator)->withSession(['panol.context_slug' => $other->slug])
            ->get(route('panoles.index'))
            ->assertRedirect(route('panoles.catalog', $other));
        $this->get(route('panoles.index', ['selector' => 1]))
            ->assertOk()->assertSee('Cambiar pañol')->assertSee('Informática')->assertSee('Redes');

        $this->post(route('panoles.context.select'), ['panol_id' => $this->panol->id])
            ->assertRedirect(route('panoles.circulation.index', $this->panol))
            ->assertSessionHas('panol.context_slug', $this->panol->slug);
    }

    public function test_consult_only_user_opens_catalog_and_cannot_open_students_or_other_panol(): void
    {
        $reader = $this->user('lector-contexto', Role::TECNICO);
        $this->membership($reader, $this->panol, consultar: true);

        $this->actingAs($reader)->get(route('panoles.index'))
            ->assertRedirect(route('panoles.catalog', $this->panol));
        $this->get(route('panoles.students.index', $this->panol))->assertForbidden();

        $other = $this->panol('otro-contexto');
        $this->get(route('panoles.catalog', $other))->assertForbidden();
    }

    public function test_lookup_and_students_search_have_distinct_post_routes(): void
    {
        $this->assertStringEndsWith('/alumnos/buscar', route('panoles.circulation.students.lookup', $this->panol));
        $this->assertStringEndsWith('/alumnos/consulta', route('panoles.students.search', $this->panol));
    }

    public function test_context_dialog_lists_only_current_authorized_panoles(): void
    {
        $other = $this->panol('redes-contexto');
        $hidden = $this->panol('sin-acceso-contexto');
        $this->membership($this->operator, $other, consultar: true);

        $response = $this->actingAs($this->operator)->get(route('panoles.students.index', $this->panol));
        $response->assertOk()->assertSee('data-bs-target="#panol-context-modal"', false)
            ->assertSee('Pañoles autorizados')->assertSee('Pañol de Redes')
            ->assertDontSee($hidden->slug);

        PanolMembership::query()->where('panol_id', $other->id)->where('user_id', $this->operator->id)->delete();
        $this->get(route('panoles.students.index', $this->panol))->assertOk()
            ->assertDontSee('data-bs-target="#panol-context-modal"', false);
        $this->post(route('panoles.context.select'), ['panol_id' => $other->id])->assertForbidden();
    }

    public function test_shared_navigation_uses_operational_order_and_hides_unavailable_destinations(): void
    {
        $catalogResponse = $this->actingAs($this->operator)->get(route('panoles.catalog', $this->panol))->assertOk();
        preg_match('/<nav class="panol-tabs".*?<\/nav>/s', $catalogResponse->getContent(), $catalogNav);
        $catalogMarkup = $catalogNav[0] ?? '';
        $mostrador = strpos($catalogMarkup, '>Mostrador<');
        $catalogo = strpos($catalogMarkup, '>Catálogo<');
        $alumnos = strpos($catalogMarkup, '>Alumnos<');
        $this->assertNotFalse($mostrador);
        $this->assertNotFalse($catalogo);
        $this->assertNotFalse($alumnos);
        $this->assertTrue($mostrador < $catalogo && $catalogo < $alumnos);

        $reader = $this->user('lector-barra', Role::TECNICO);
        $this->membership($reader, $this->panol, consultar: true);
        $readerResponse = $this->actingAs($reader)->get(route('panoles.catalog', $this->panol))->assertOk();
        preg_match('/<nav class="panol-tabs".*?<\/nav>/s', $readerResponse->getContent(), $readerNav);
        $readerMarkup = $readerNav[0] ?? '';
        $this->assertStringContainsString('>Catálogo<', $readerMarkup);
        $this->assertStringNotContainsString('>Mostrador<', $readerMarkup);
        $this->assertStringNotContainsString('>Alumnos<', $readerMarkup);
    }

    public function test_zero_access_is_explained_and_superadmin_does_not_bypass_panol_membership(): void
    {
        $superadmin = $this->user('superadmin-sin-contexto', Role::SUPERADMIN);
        $this->actingAs($superadmin)->get(route('panoles.index'))
            ->assertOk()->assertSee('Sin acceso a un pañol')->assertDontSee('href="'.route('panoles.index').'"', false);
        $this->get(route('panoles.circulation.index', $this->panol))->assertForbidden();
    }

    public function test_revoked_or_archived_context_is_rejected_and_removed_from_session(): void
    {
        $this->actingAs($this->operator)->withSession(['panol.context_slug' => $this->panol->slug]);
        PanolMembership::query()->where('panol_id', $this->panol->id)->where('user_id', $this->operator->id)->delete();

        $this->get(route('panoles.circulation.index', $this->panol))
            ->assertForbidden()->assertSessionMissing('panol.context_slug');
        $this->get(route('panoles.index'))->assertOk()->assertSee('Sin acceso a un pañol');
    }

    public function test_archived_panol_context_is_rejected_and_removed_from_session(): void
    {
        $this->actingAs($this->operator)->withSession(['panol.context_slug' => $this->panol->slug]);
        $this->panol->forceFill(['activo' => false])->save();

        $this->get(route('panoles.circulation.index', $this->panol))
            ->assertNotFound()->assertSessionMissing('panol.context_slug');
        $this->get(route('panoles.index'))->assertOk()->assertSee('Sin acceso a un pañol');
    }

    public function test_student_search_is_operational_panol_scoped_and_keeps_rut_out_of_the_url(): void
    {
        $student = app(CirculationService::class)->registerStudent($this->panol, $this->operator, '11.111.111-1', 'Andrea Fuentes Soto');
        $unit = $this->unit('00001234');
        $due = now('America/Santiago')->addDays(2)->format('Y-m-d\\TH:i');
        $loan = app(CirculationService::class)->checkout($this->panol, $student, $this->operator, $due, (string) Str::uuid(), [
            ['tipo' => 'unidad', 'id' => $unit->id, 'cantidad' => 1],
        ]);
        DB::table('panol_prestamos')->where('id', $loan->id)->update(['vence_at' => now('UTC')->subMinute()->format('Y-m-d H:i:s')]);

        $response = $this->actingAs($this->operator)->post(route('panoles.students.search', $this->panol), ['rut' => '11.111.111-1']);
        $response->assertOk()->assertSee('Andrea Fuentes Soto')->assertSee('11.111.111-1')
            ->assertSee('1 préstamo vigente')->assertSee('Atrasado')->assertSee('Cable de red')
            ->assertSee(route('panoles.circulation.history', [$this->panol, 'alumno' => $student->id]), false)
            ->assertSee(route('panoles.circulation.index', [$this->panol, 'modo' => 'devolver']), false);
        $this->assertStringNotContainsString('11.111.111-1', route('panoles.students.search', $this->panol));
        $this->assertSame($student->id, PanolStudent::query()->where('panol_id', $this->panol->id)->first()?->id);
    }

    public function test_valid_rut_without_a_match_and_invalid_rut_show_safe_messages(): void
    {
        $this->actingAs($this->operator)->post(route('panoles.students.search', $this->panol), ['rut' => '22.222.222-2'])
            ->assertOk()->assertSee('Alumno no encontrado')->assertDontSee('Andrea Fuentes Soto');
        $this->post(route('panoles.students.search', $this->panol), ['rut' => '11.111.111-2'])
            ->assertOk()->assertSee('Ingresa un RUT válido');
    }

    private function user(string $username, string $roleCode): User
    {
        $role = Role::query()->where('codigo', $roleCode)->firstOrFail();

        return User::query()->create([
            'rol_id' => $role->id,
            'name' => ucfirst($username),
            'email' => $username.'@example.test',
            'username' => $username,
            'password' => 'Password1234',
            'activo' => true,
            'debe_cambiar_password' => false,
        ]);
    }

    private function panol(string $slug): Panol
    {
        return Panol::query()->create([
            'slug' => $slug,
            'nombre' => $slug === 'informatica-contexto' ? 'Pañol de Informática' : 'Pañol de Redes',
            'activo' => true,
            'creado_por' => $this->operator->id,
        ]);
    }

    private function membership(User $user, Panol $panol, bool $consultar = false, bool $operar = false): void
    {
        PanolMembership::query()->create([
            'panol_id' => $panol->id,
            'user_id' => $user->id,
            'puede_consultar' => $consultar,
            'puede_operar_prestamos' => $operar,
        ]);
    }

    private function unit(string $code): PanolUnit
    {
        $material = PanolMaterial::query()->create([
            'panol_id' => $this->panol->id,
            'clave_normalizada' => 'cable-red-contexto',
            'nombre_visible' => 'Cable de red',
            'categoria' => 'Cable de red',
            'marca' => 'Genérico',
            'modelo' => 'R2',
            'creado_por' => $this->operator->id,
        ]);
        $locationId = DB::table('panol_ubicaciones')->insertGetId([
            'panol_id' => $this->panol->id, 'nombre' => 'S201', 'clave_normalizada' => 's201-contexto', 'activo' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return PanolUnit::query()->create([
            'panol_id' => $this->panol->id,
            'material_id' => $material->id,
            'ubicacion_id' => $locationId,
            'codigo_instituto' => $code,
            'serial' => 'SERIAL-CONTEXTO-1',
            'estado_material' => 'Disponible',
            'disponibilidad' => 'disponible',
            'identidad_origen' => hash('sha256', 'context-unit-'.$code),
        ]);
    }
}
