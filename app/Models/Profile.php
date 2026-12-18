<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// Datos complementarios del perfil del usuario.
class Profile extends Model
{
    protected $fillable = [
        'user_id',
        'telefono',
        'dni',
        'cargo'
    ];

    public function user() : BelongsTo{
        return $this->belongsTo(User::class);
    }
}
