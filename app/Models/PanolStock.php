<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['panol_id', 'material_id', 'ubicacion_id', 'cantidad', 'disponibilidad', 'identidad_origen', 'importacion_origen_id', 'retirado_at', 'retirado_por', 'motivo_baja'])]
class PanolStock extends Model
{
    protected $table = 'panol_saldos';

    protected function casts(): array
    {
        return ['cantidad' => 'integer'];
    }

    public function material(): BelongsTo
    {
        return $this->belongsTo(PanolMaterial::class, 'material_id');
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(PanolLocation::class, 'ubicacion_id');
    }

    public function conditions(): HasMany
    {
        return $this->hasMany(PanolStockCondition::class, 'saldo_id');
    }
}
