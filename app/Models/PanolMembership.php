<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['panol_id', 'user_id', 'puede_consultar', 'puede_gestionar_catalogo', 'puede_importar', 'puede_confirmar_importacion', 'puede_descargar', 'puede_operar_prestamos', 'puede_resolver_incidencias'])]
class PanolMembership extends Model
{
    protected $table = 'panol_membresias';

    protected function casts(): array
    {
        return [
            'puede_consultar' => 'boolean',
            'puede_gestionar_catalogo' => 'boolean',
            'puede_importar' => 'boolean',
            'puede_confirmar_importacion' => 'boolean',
            'puede_descargar' => 'boolean',
            'puede_operar_prestamos' => 'boolean',
            'puede_resolver_incidencias' => 'boolean',
        ];
    }

    public function panol(): BelongsTo
    {
        return $this->belongsTo(Panol::class, 'panol_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
