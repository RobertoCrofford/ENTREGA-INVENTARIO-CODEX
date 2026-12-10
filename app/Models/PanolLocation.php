<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['panol_id', 'nombre', 'clave_normalizada', 'activo'])]
class PanolLocation extends Model
{
    protected $table = 'panol_ubicaciones';

    public function panol(): BelongsTo
    {
        return $this->belongsTo(Panol::class, 'panol_id');
    }
}
