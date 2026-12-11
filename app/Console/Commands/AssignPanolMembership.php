<?php

namespace App\Console\Commands;

use App\Models\Panol;
use App\Models\PanolMembership;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class AssignPanolMembership extends Command
{
    protected $signature = 'panol:membership {panol : Slug del pañol} {username : Usuario activo} {profile : consulta|catalogo|importacion|confirmacion|encargado}';

    protected $description = 'Asigna capacidades explícitas de un pañol a un usuario.';

    public function handle(): int
    {
        $profiles = [
            'consulta' => [true, false, false, false, false, false, false],
            'catalogo' => [true, true, false, false, false, false, false],
            'importacion' => [true, false, true, false, false, false, false],
            'confirmacion' => [true, false, true, true, true, false, false],
            'encargado' => [true, true, true, true, true, true, true],
        ];
        $profile = (string) $this->argument('profile');
        if (! isset($profiles[$profile])) {
            $this->components->error('El perfil no es válido. Usa consulta, catalogo, importacion, confirmacion o encargado.');

            return self::INVALID;
        }
        $panol = Panol::query()->where('slug', (string) $this->argument('panol'))->first();
        $user = User::query()->where('username', (string) $this->argument('username'))->where('activo', true)->first();
        if (! $panol || ! $user) {
            $this->components->error('No se encontró el pañol o el usuario activo.');

            return self::FAILURE;
        }

        [$canView, $canManage, $canImport, $canConfirm, $canDownload, $canLoans, $canResolveIncidents] = $profiles[$profile];
        DB::transaction(fn () => PanolMembership::query()->updateOrCreate(
            ['panol_id' => $panol->id, 'user_id' => $user->id],
            [
                'puede_consultar' => $canView,
                'puede_gestionar_catalogo' => $canManage,
                'puede_importar' => $canImport,
                'puede_confirmar_importacion' => $canConfirm,
                'puede_descargar' => $canDownload,
                'puede_operar_prestamos' => $canLoans,
                'puede_resolver_incidencias' => $canResolveIncidents,
            ],
        ));

        $this->components->info('Membresía actualizada.');
        $this->line('Pañol: '.$panol->slug.' · Usuario: '.$user->username.' · Perfil: '.$profile);

        return self::SUCCESS;
    }
}
