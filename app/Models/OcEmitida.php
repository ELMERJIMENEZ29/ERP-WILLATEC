<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Traits\LogsActivity;

// Ordenes de compra emitidas a proveedores.
class OcEmitida extends Model
{
    use Auditable, LogsActivity;

    public const ESTADO_EMITIDA = 'emitida';

    protected $fillable = [
        'numero',
        'fecha_emision',
        'estado',
        'proveedor',
        'proveedor_id',
        'proveedor_ruc',
        'proveedor_direccion',
        'proveedor_telefono',
        'proveedor_contacto',
        'proveedor_correo',
        'observaciones',
        'mostrar_referencia_cotizacion',
        'factura_path',
        'factura_uploaded_by',
        'comprobante_pago_path',
        'comprobante_pago_uploaded_by',
        'pdf_path',
        'moneda',
        'subtotal',
        'igv',
        'total',
        'cliente_nombre',
        'cliente_ruc',
        'cliente_contacto',
        'cliente_correo',
        'cotizacion_id',
        'cliente_id',
        'user_id',
    ];

    protected $appends = [
        'documentos_completos',
        'documentos_faltantes',
    ];

    protected $casts = [
        'mostrar_referencia_cotizacion' => 'boolean',
    ];

    public function items(): HasMany
    {
        return $this->hasMany(OcEmitidaItem::class);
    }

    public function documentosAdicionales(): HasMany
    {
        return $this->hasMany(OcDocumentoAdicional::class);
    }

    public function cotizacion(): BelongsTo
    {
        return $this->belongsTo(Cotizacion::class);
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function proveedorRelacion(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class, 'proveedor_id');
    }

    /**
     * @return array<int, string>
     */
    public function documentosFaltantes(): array
    {
        return collect([
            'factura' => $this->factura_path,
            'comprobante_pago' => $this->comprobante_pago_path,
        ])->filter(fn (?string $path): bool => blank($path))->keys()->values()->all();
    }

    // Indica si la orden tiene todos los documentos requeridos.
    public function getDocumentosCompletosAttribute(): bool
    {
        return $this->documentosFaltantes() === [];
    }

    /**
     * @return array<int, string>
     */
    // Identifica los documentos requeridos que aun faltan.
    public function getDocumentosFaltantesAttribute(): array
    {
        return $this->documentosFaltantes();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fecha_emision' => 'date:Y-m-d',
            'subtotal' => 'decimal:2',
            'igv' => 'decimal:2',
            'total' => 'decimal:2',
        ];
    }
}
