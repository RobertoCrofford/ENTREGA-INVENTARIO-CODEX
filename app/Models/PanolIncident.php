<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['panol_id', 'prestamo_item_id', 'devolucion_id', 'registrada_por', 'detalle', 'estado', 'resuelta_por', 'resuelta_at', 'resolucion'])]
class PanolIncident extends Model
{
    protected $table = 'panol_incidencias';

    public function item(): BelongsTo
    {
        return $this->belongsTo(PanolLoanItem::class, 'prestamo_item_id');
    }
}
