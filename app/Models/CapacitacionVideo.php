<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\Traits\LogsActivity;

// Videos de capacitacion vinculados a un proceso.
class CapacitacionVideo extends Model
{
    use Auditable, LogsActivity, SoftDeletes;

    protected $table = 'capacitacion_videos';

    protected $fillable = [
        'titulo', 'descripcion', 'modulo', 'proceso_key', 'video_path',
        'video_mime', 'video_size', 'video_name', 'activo', 'created_by', 'updated_by',
    ];

    protected $casts = [
        'activo' => 'boolean',
        'video_size' => 'integer',
    ];

    protected $hidden = ['video_path'];

    public function creador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function actualizador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    // Limita la consulta a tutoriales activos.
    public function scopeActivos(Builder $query): Builder
    {
        return $query->where('activo', true);
    }

    protected function auditModelName(): string
    {
        return 'Video de capacitacion';
    }
}
