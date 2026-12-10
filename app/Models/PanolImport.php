<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['uuid', 'panol_id', 'archivo_nombre', 'archivo_ruta', 'estado', 'filas_total', 'filas_aceptadas', 'filas_revision', 'filas_bloqueadas', 'hojas_json', 'contenido_revision', 'creado_por', 'confirmado_por', 'confirmado_at'])]
class PanolImport extends Model
{
    protected $table = 'panol_importaciones';

    protected function casts(): array
    {
        return [
            'hojas_json' => 'array',
            'confirmado_at' => 'datetime',
        ];
    }

    public function panol(): BelongsTo
    {
        return $this->belongsTo(Panol::class, 'panol_id');
    }

    public function rows(): HasMany
    {
        return $this->hasMany(PanolImportRow::class, 'importacion_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creado_por');
    }

    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmado_por');
    }
}
