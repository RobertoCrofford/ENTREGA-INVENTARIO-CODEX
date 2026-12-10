<?php

namespace App\Console\Commands;

use App\Models\Panol;
use Illuminate\Console\Command;

class CreatePanol extends Command
{
    protected $signature = 'panol:create {slug : Identificador corto del pañol} {name : Nombre visible del pañol}';

    protected $description = 'Crea el espacio independiente de un pañol.';

    public function handle(): int
    {
        $slug = trim((string) $this->argument('slug'));
        $name = trim((string) $this->argument('name'));
        if (! preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) || mb_strlen($name) < 2 || mb_strlen($name) > 160) {
            $this->components->error('Usa un slug en minúsculas separado por guiones y un nombre de 2 a 160 caracteres.');

            return self::INVALID;
        }

        $panol = Panol::query()->firstOrCreate(['slug' => $slug], ['nombre' => $name, 'activo' => true]);
        $this->components->info($panol->wasRecentlyCreated ? 'Pañol creado.' : 'El pañol ya existía; no se modificó.');
        $this->line('Slug: '.$panol->slug);

        return self::SUCCESS;
    }
}
