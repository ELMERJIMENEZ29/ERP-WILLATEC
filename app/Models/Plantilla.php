<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// Plantillas disponibles para cotizaciones.
class Plantilla extends Model
{
    protected $fillable = [
        'nombre',
        'incluye_igv',
        'formato_pdf',
        'activo',
    ];

}
