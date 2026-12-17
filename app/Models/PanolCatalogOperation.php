<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['uuid', 'panol_id', 'creado_por', 'confirmado_por', 'accion', 'estado', 'motivo', 'objetivos_json', 'cambios_json', 'alcance_json', 'huella_estado', 'confirmado_at'])]
class PanolCatalogOperation extends Model
{
    protected $table = 'panol_catalogo_operaciones';

    protected function casts(): array
    {
        return [
            'objetivos_json' => 'array',
            'cambios_json' => 'array',
            'alcance_json' => 'array',
            'confirmado_at' => 'immutable_datetime',
        ];
    }

    public function panol(): BelongsTo
    {
        return $this->belongsTo(Panol::class, 'panol_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creado_por');
    }
}
