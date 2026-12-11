<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['prestamo_id', 'tipo', 'unidad_id', 'saldo_id', 'cantidad', 'material_snapshot', 'ubicacion_snapshot', 'codigo_snapshot', 'serial_snapshot', 'devuelta', 'devuelta_at', 'condicion_devolucion'])]
class PanolLoanItem extends Model
{
    protected $table = 'panol_prestamo_items';

    protected function casts(): array
    {
        return ['cantidad' => 'integer', 'devuelta' => 'integer'];
    }

    public function loan(): BelongsTo
    {
        return $this->belongsTo(PanolLoan::class, 'prestamo_id');
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(PanolUnit::class, 'unidad_id');
    }

    public function stock(): BelongsTo
    {
        return $this->belongsTo(PanolStock::class, 'saldo_id');
    }

    public function incidents(): HasMany
    {
        return $this->hasMany(PanolIncident::class, 'prestamo_item_id');
    }
}
