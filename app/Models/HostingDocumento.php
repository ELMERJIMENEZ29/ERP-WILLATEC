<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Traits\LogsActivity;

// Documentos asociados a un servicio de hosting.
class HostingDocumento extends Model
{
    use Auditable, LogsActivity;

    protected $fillable = [
        'hosting_id',
        'nombre_original',
        'path',
        'mime_type',
        'size',
        'created_by',
    ];

    protected $appends = [
        'url',
    ];

    public function hosting(): BelongsTo
    {
        return $this->belongsTo(Hosting::class);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    // Expone la URL correspondiente a la ruta del documento.
    public function getUrlAttribute(): ?string
    {
        return $this->path ? Storage::disk('public')->url($this->path) : null;
    }

    protected function auditModelName(): string
    {
        return 'Documento de hosting';
    }
}
