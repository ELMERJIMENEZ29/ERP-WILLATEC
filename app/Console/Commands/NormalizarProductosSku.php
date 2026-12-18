<?php

// COMANDO PARA NORMALIZAR LOS SKUS LEGACY DE LOS PRODUCTOS

namespace App\Console\Commands;

use App\Services\ProductoSkuNormalizationService;
use Illuminate\Console\Command;

class NormalizarProductosSku extends Command
{
    // SE DEFINE EL NOMBRE DEL COMANDO Y SUS OPCIONES
    protected $signature = 'productos:normalizar-skus
        {--dry-run : Solo previsualiza los cambios}
        {--apply : Aplica el lote}
        {--limit=25 : Cantidad maxima de productos a procesar}';

    // SE DEFINE LA DESCRIPCIÓN DEL COMANDO
    protected $description = 'Previsualiza o aplica la normalizacion segura de SKUs legacy de productos.';

    // SE DEFINE EL MÉTODO PRINCIPAL QUE SE EJECUTA CUANDO SE LLAMA AL COMANDO
    public function handle(ProductoSkuNormalizationService $service): int
    {
        // SE OBTIENE EL VALOR DE LA OPCIÓN "limit" PARA DETERMINAR CUÁNTOS PRODUCTOS PROCESAR, ASEGURÁNDOSE DE QUE ESTÉ ENTRE 1 Y 100
        $limit = max(1, min((int) $this->option('limit'), 100));
        // SE OBTIENE EL VALOR DE LA OPCIÓN "apply" PARA DETERMINAR SI SE APLICAN LOS CAMBIOS O SOLO SE PREVISUALIZAN
        $apply = (bool) $this->option('apply');

        // SE VERIFICA SI NO SE HA ESPECIFICADO NINGUNA OPCIÓN DE EJECUCIÓN; SI NO SE HA ESPECIFICADO, SE MUESTRA UNA ADVERTENCIA Y SE TERMINA EL COMANDO
        if (! $apply && ! $this->option('dry-run')) {
            $this->warn('Usa --dry-run para previsualizar o --apply para aplicar.');

            // SE RETORNA EL CÓDIGO DE ERROR DEL COMANDO
            return self::FAILURE;
        }

        // SE LLAMA AL SERVICIO PARA OBTENER EL RESULTADO DE LA NORMALIZACIÓN DE SKUs, YA SEA APLICANDO LOS CAMBIOS O SOLO PREVISUALIZÁNDOLOS
        $result = $apply
            ? $service->apply($limit)
            : $service->preview($limit);

        // SE PROCESA EL RESULTADO PARA FORMATEARLO EN UNA TABLA QUE SE MOSTRARÁ EN LA SALIDA DEL COMANDO
        $rows = collect($result['items'] ?? [])->map(fn (array $row): array => [
            // SE FORMATEAN LOS DATOS DE CADA PRODUCTO PARA MOSTRARLOS EN LA TABLA DE SALIDA
            'ID' => $row['id'] ?? null,
            'codigo' => $row['codigo'] ?? null,
            'sku_actual' => $row['sku_actual'] ?? null,
            'sku_nuevo' => $row['sku_nuevo'] ?? null,
            'producto' => $row['producto'] ?? null,
            'woo' => ($row['vinculado_woocommerce'] ?? false) ? 'SI' : 'NO',
            'woo_product_id' => $row['woo_product_id'] ?? '-',
            'estado' => $row['estado'] ?? null,
            'mensaje' => $row['mensaje'] ?? null,
        ])->all();

        // SE MUESTRA LA TABLA DE RESULTADOS EN LA SALIDA DEL COMANDO
        $this->table(
            ['ID', 'codigo', 'sku_actual', 'sku_nuevo', 'producto', 'woo', 'woo_product_id', 'estado', 'mensaje'],
            $rows
        );

        // SE MUESTRA UN RESUMEN DE LOS RESULTADOS Y EL NÚMERO DE PRODUCTOS LEGACY RESTANTES POR PROCESAR
        $this->info('Resumen: '.json_encode($result['resumen'] ?? [], JSON_UNESCAPED_UNICODE));
        $this->info('Legacy restante: '.($result['total_legacy_restante'] ?? $result['total_legacy'] ?? 0));

        // SE RETORNA EL CÓDIGO DE ÉXITO DEL COMANDO
        return self::SUCCESS;
    }
}
