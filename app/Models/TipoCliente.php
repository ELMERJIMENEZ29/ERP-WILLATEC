<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

// Catalogo de tipos de cliente.
class TipoCliente extends Model
{
    protected $fillable = [
        'nombre',
    ];

    public function clientes() : HasMany
    {
        return $this->hasMany(Cliente::class);
    }
}
