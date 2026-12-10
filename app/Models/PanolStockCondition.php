<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['saldo_id', 'condicion_clave', 'estado_material', 'cantidad'])]
class PanolStockCondition extends Model
{
    protected $table = 'panol_condiciones_saldo';

    protected function casts(): array
    {
        return ['cantidad' => 'integer'];
    }

    public function stock(): BelongsTo
    {
        return $this->belongsTo(PanolStock::class, 'saldo_id');
    }
}
