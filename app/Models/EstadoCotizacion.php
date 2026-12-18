<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

// Catalogo de estados de una cotizacion.
class EstadoCotizacion extends Model
{
    protected $table = 'estado_cotizaciones';

    protected $fillable = [
        'nombre',
    ];

    public function cotizaciones() : HasMany
    {
        return $this->hasMany(Cotizacion::class);
    }
}
