<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

// Plataformas de origen de los requerimientos.
class Plataforma extends Model
{
    protected $fillable = [
        'nombre'
        ];

    //RELACIONES

    public function cotizacion() : HasOne{
        return $this->hasOne(Cotizacion::class);
    }
}
