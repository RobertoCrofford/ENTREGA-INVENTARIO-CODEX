<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['panol_id', 'rut_cifrado', 'rut_busqueda', 'nombre', 'registrado_por'])]
#[Hidden(['rut_cifrado', 'rut_busqueda'])]
class PanolStudent extends Model
{
    protected $table = 'panol_alumnos';

    protected function casts(): array
    {
        return ['rut_cifrado' => 'encrypted'];
    }

    public function panol(): BelongsTo
    {
        return $this->belongsTo(Panol::class);
    }
}
