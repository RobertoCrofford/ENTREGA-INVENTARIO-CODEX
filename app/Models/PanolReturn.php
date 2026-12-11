<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['panol_id', 'prestamo_id', 'recibido_por', 'idempotency_key', 'contenido_hash', 'recibida_at'])]
class PanolReturn extends Model
{
    protected $table = 'panol_devoluciones';

    public function loan(): BelongsTo
    {
        return $this->belongsTo(PanolLoan::class, 'prestamo_id');
    }
}
