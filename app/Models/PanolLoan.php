<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['panol_id', 'alumno_id', 'entregado_por', 'vence_at', 'estado', 'idempotency_key', 'contenido_hash', 'cerrado_at'])]
class PanolLoan extends Model
{
    protected $table = 'panol_prestamos';

    public function panol(): BelongsTo
    {
        return $this->belongsTo(Panol::class, 'panol_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(PanolStudent::class, 'alumno_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PanolLoanItem::class, 'prestamo_id');
    }
}
