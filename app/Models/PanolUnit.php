<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['panol_id', 'material_id', 'ubicacion_id', 'activo_institucional_id', 'codigo_instituto', 'serial', 'estado_material', 'comentario', 'disponibilidad', 'identidad_origen', 'importacion_origen_id', 'retirado_at', 'retirado_por', 'motivo_baja'])]
class PanolUnit extends Model
{
    protected $table = 'panol_unidades';

    public function material(): BelongsTo
    {
        return $this->belongsTo(PanolMaterial::class, 'material_id');
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(PanolLocation::class, 'ubicacion_id');
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'activo_institucional_id');
    }
}
