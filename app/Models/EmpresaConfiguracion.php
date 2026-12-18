<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// Configuracion y datos de la empresa.
class EmpresaConfiguracion extends Model
{
    protected $table = 'empresa_configuraciones';

    protected $fillable = [
        'nombre',
        'ruc',
        'direccion',
        'telefono',
        'correo',
    ];

    public static function current(): self
    {
        return self::query()->firstOrCreate([]);
    }
}
