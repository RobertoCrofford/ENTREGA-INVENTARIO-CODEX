<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Services\Panol\CatalogText;

#[Fillable(['panol_id', 'clave_normalizada', 'nombre_visible', 'busqueda_normalizada', 'categoria', 'marca', 'modelo', 'creado_por'])]
class PanolMaterial extends Model
{
    protected $table = 'panol_materiales';

    protected static function booted(): void
    {
        static::saving(function (self $material): void {
            $label = trim((string) $material->nombre_visible);
            $material->nombre_visible = $label !== '' ? $label : trim((string) $material->categoria);
            $material->busqueda_normalizada = CatalogText::normalizeSearch(
                (string) $material->nombre_visible,
                (string) $material->categoria,
                (string) $material->marca,
                (string) $material->modelo,
            );
        });
    }

    public function panol(): BelongsTo
    {
        return $this->belongsTo(Panol::class, 'panol_id');
    }
}
