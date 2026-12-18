<?php

// COMMANDO DE CONSOLA PARA SINCRONIZAR EL CATALOGO DE PRODUCTOS EXTERNOS DESDE LOS ITEMS DE COTIZACION HISTORICOS

namespace App\Console\Commands;

use App\Models\CotizacionItem;
use App\Models\ProductoExterno;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SyncProductosExternos extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    // SE DEFINE EL NOMBRE DEL COMANDO DE CONSOLA PARA SINCRONIZAR PRODUCTOS EXTERNOS
    protected $signature = 'productos-externos:sync';

    /**
     * The console command description.
     *
     * @var string
     */
    // SE DEFINE LA DESCRIPCIÓN DEL COMANDO DE CONSOLA PARA SINCRONIZAR PRODUCTOS EXTERNOS
    protected $description = 'Sincroniza el catalogo de productos externos desde cotizacion_items historicos';

    /**
     * Execute the console command.
     */
    // SE DEFINE EL MÉTODO PRINCIPAL QUE SE EJECUTA CUANDO SE LLAMA AL COMANDO DE CONSOLA
    public function handle(): int
    {
        // SE INICIALIZAN CONTADORES PARA LOS PRODUCTOS CREADOS Y LOS ITEMS VINCULADOS
        $created = 0;
        $linked = 0;

        // SE CONSULTAN LOS ITEMS DE COTIZACION QUE NO TIENEN PRODUCTO ASOCIADO Y SE PROCESAN EN BLOQUES DE 500
        CotizacionItem::query()
            ->with('cotizacion:id,moneda_id,plantilla_id')
            ->whereNull('producto_id')
            // SE FILTRAN LOS ITEMS QUE NO TIENEN PRODUCTO EXTERNO ASOCIADO (NULL O 0)
            ->where(function ($query): void {
                $query->whereNull('producto_externo_id')
                    ->orWhere('producto_externo_id', 0);
            })
            ->orderBy('id')
            // SE PROCESAN LOS ITEMS EN BLOQUES DE 500 PARA OPTIMIZAR EL USO DE MEMORIA Y TIEMPO DE EJECUCIÓN
            ->chunkById(500, function ($items) use (&$created, &$linked): void {
                // SE PROCESA CADA ITEM DENTRO DE UNA TRANSACCIÓN PARA ASEGURAR LA CONSISTENCIA DE LOS DATOS
                foreach ($items as $item) {
                    // SE INICIA UNA TRANSACCIÓN DE BASE DE DATOS PARA CADA ITEM
                    DB::transaction(function () use ($item, &$created, &$linked): void {
                        // SE GENERA UN FINGERPRINT ÚNICO PARA EL ITEM ACTUAL Y SE BUSCA UN PRODUCTO EXTERNO EXISTENTE CON ESE FINGERPRINT
                        $fingerprint = ProductoExterno::fingerprintFrom($item->toArray());
                        $productoExterno = ProductoExterno::where('fingerprint', $fingerprint)->first();

                        // SI NO SE ENCUENTRA UN PRODUCTO EXTERNO EXISTENTE, SE CREA UNO NUEVO CON LOS DATOS DEL ITEM ACTUAL
                        if (! $productoExterno) {
                            $productoExterno = ProductoExterno::create([
                                // SE ASIGNA EL NOMBRE DEL PRODUCTO EXTERNO A PARTIR DEL NOMBRE DEL ITEM DE COTIZACION
                                'descripcion' => $item->descripcion,
                                'marca' => $item->marca,
                                'codigo' => $item->codigo,
                                'unidad_medida' => $item->unidad_medida ?: 'UND',
                                'proveedor' => $item->proveedor,
                                'link_proveedor' => $item->link_proveedor,
                                'costo_base_referencial' => $item->costo_base ?? 0,
                                'moneda_id' => $item->cotizacion?->moneda_id,
                                'precio_incluye_igv' => $this->plantillaIncluyeIgv($item->cotizacion?->plantilla_id),
                                'plantilla_origen_id' => $item->cotizacion?->plantilla_id,
                                'imagen' => $item->imagen,
                                'garantia_meses' => $item->garantia_meses,
                                'disponibilidad_tipo' => $item->disponibilidad_tipo,
                                'disponibilidad_dias' => $item->disponibilidad_dias,
                                'stock' => $item->stock ?? 0,
                                'fingerprint' => $fingerprint,
                                'activo' => true,
                            ]);
                            // SE INCREMENTA EL CONTADOR DE PRODUCTOS CREADOS
                            $created++;
                        }

                        // SE ACTUALIZA EL ITEM DE COTIZACION PARA VINCULARLO AL PRODUCTO EXTERNO CORRESPONDIENTE
                        $item->update(['producto_externo_id' => $productoExterno->id]);
                        // SE INCREMENTA EL CONTADOR DE ITEMS VINCULADOS
                        $linked++;
                    });
                }
            });

        // SE MUESTRAN LOS RESULTADOS DE LA SINCRONIZACIÓN EN LA CONSOLA
        $this->info("Productos externos creados: {$created}");
        $this->info("Items vinculados: {$linked}");

        // SE RETORNA EL CÓDIGO DE ÉXITO DEL COMANDO DE CONSOLA
        return self::SUCCESS;
    }

    // SE DEFINE UN MÉTODO PRIVADO PARA DETERMINAR SI UNA PLANTILLA INCLUYE IGV BASÁNDONOS EN SU ID
    private function plantillaIncluyeIgv(?int $plantillaId): ?bool
    {
        // SI NO SE PROPORCIONA UN ID DE PLANTILLA, SE RETORNA NULL
        if (! $plantillaId) {
            return null;
        }

        // SE VERIFICA SI EL ID DE LA PLANTILLA ESTÁ EN UNA LISTA DE PLANTILLAS QUE INCLUYEN IGV
        if (in_array($plantillaId, [1, 2, 3, 4, 5], true)) {
            return in_array($plantillaId, [3, 5], true);
        }

        // SI EL ID DE LA PLANTILLA NO ESTÁ EN LA LISTA, SE RETORNA NULL
        return null;
    }
}
