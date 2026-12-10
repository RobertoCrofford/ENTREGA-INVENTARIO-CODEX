<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['importacion_id', 'hoja', 'fila', 'datos_json', 'tipos_celda_json', 'revision_json', 'resultado', 'identificador_numerico_confirmado', 'clave_fila', 'clave_grupo', 'filas_grupo', 'activos_candidatos_json', 'activo_resuelto_id', 'unidad_creada_id', 'saldo_creado_id'])]
class PanolImportRow extends Model
{
    protected $table = 'panol_importacion_filas';

    protected function casts(): array
    {
        return [
            'datos_json' => 'array',
            'tipos_celda_json' => 'array',
            'revision_json' => 'array',
            'identificador_numerico_confirmado' => 'boolean',
            'activos_candidatos_json' => 'array',
        ];
    }

    public function import(): BelongsTo
    {
        return $this->belongsTo(PanolImport::class, 'importacion_id');
    }
}
