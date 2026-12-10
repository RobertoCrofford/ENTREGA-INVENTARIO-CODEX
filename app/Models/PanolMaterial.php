<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['panol_id', 'clave_normalizada', 'categoria', 'marca', 'modelo', 'creado_por'])]
class PanolMaterial extends Model
{
    protected $table = 'panol_materiales';

    public function panol(): BelongsTo
    {
        return $this->belongsTo(Panol::class, 'panol_id');
    }
}
