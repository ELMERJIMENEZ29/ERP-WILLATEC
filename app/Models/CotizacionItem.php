<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Traits\LogsActivity;

// Partidas de una cotizacion con sus datos de producto y precio.
class CotizacionItem extends Model
{
    use Auditable, LogsActivity;

    protected $appends = [
        'imagen_url',
    ];

    protected $fillable = [
        'descripcion',
        'cantidad',
        'aplica_costos_adicionales',
        'destino_entrega',
        'nota',
        'marca',
        'modelo',
        'codigo',
        'unidad_medida',
        'disponibilidad',
        'costo_unitario',
        'costo_base',
        'margen',
        'precio_venta',
        'subtotal',
        'imagen',
        'orden',
        'cotizacion_id',
        'producto_id',
        'producto_externo_id',
        'tipo',
        'estado_cotizacion_item_id',
        'costo_total',
        'ganancia',
        'garantia_meses',
        'disponibilidad_tipo',
        'disponibilidad_dias',
        'proveedor',
        'link_proveedor',
        'stock',
        'importacion_calculo',
    ];

    public function cotizacion(): BelongsTo
    {
        return $this->belongsTo(Cotizacion::class);
    }

    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class);
    }

    public function productoExterno(): BelongsTo
    {
        return $this->belongsTo(ProductoExterno::class);
    }

    public function estadoCotizacionItem(): BelongsTo
    {
        return $this->belongsTo(EstadoCotizacionItem::class, 'estado_cotizacion_item_id');
    }

    public function proveedores(): HasMany
    {
        return $this->hasMany(CotizacionItemProveedor::class)->orderBy('orden');
    }

    public function destinosEntrega(): HasMany
    {
        return $this->hasMany(CotizacionItemDestino::class, 'cotizacion_item_id')->orderBy('id');
    }

    // Convierte la ruta almacenada en una URL para mostrar la imagen.
    protected function imagenUrl(): Attribute
    {
        return Attribute::get(
            fn (): ?string => $this->imagen ? Storage::disk('public')->url($this->imagen) : null
        );
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'cantidad' => 'integer',
            'aplica_costos_adicionales' => 'boolean',
            'importacion_calculo' => 'array',
        ];
    }

    protected function auditModelName(): string
    {
        return 'Item de cotizacion';
    }
}
