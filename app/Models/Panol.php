<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['slug', 'nombre', 'activo', 'creado_por'])]
class Panol extends Model
{
    protected $table = 'panoles';

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(PanolMembership::class, 'panol_id');
    }

    public function locations(): HasMany
    {
        return $this->hasMany(PanolLocation::class, 'panol_id');
    }

    public function imports(): HasMany
    {
        return $this->hasMany(PanolImport::class, 'panol_id');
    }

    public function units(): HasMany
    {
        return $this->hasMany(PanolUnit::class, 'panol_id');
    }

    public function stocks(): HasMany
    {
        return $this->hasMany(PanolStock::class, 'panol_id');
    }
}
