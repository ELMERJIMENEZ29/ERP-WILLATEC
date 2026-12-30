<?php

namespace Database\Seeders;

use App\Http\Controllers\Api\ChequeController;
use App\Models\{Compra, CompraItem, Cotizacion, CotizacionItem, OcRecibida, Producto, RequerimientoCompra, User};
use App\Services\{ComprobanteService, CuentaPorCobrarService, CuentaPorPagarService, OcAtencionService, RecepcionCompraService};
use Illuminate\Database\Seeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Bus, DB, Http, Mail, Notification, Queue};

final class DemostracionLocalSeeder extends Seeder
{
    public function run(): void
    {
        if (
            ! app()->environment('local') || ! app()->runningInConsole() || app()->configurationIsCached()
            || DB::getDefaultConnection() !== 'pgsql' || config('database.connections.pgsql.host') !== '127.0.0.1'
            || config('database.connections.pgsql.username') !== 'erp_dev'
            || config('database.connections.pgsql.database') !== 'erp_willatec'
            || (int) config('database.connections.pgsql.port') !== 5432
            || ! DB::selectOne("select 1 where current_database()='erp_willatec' and current_user='erp_dev' and inet_server_port()=5432 and inet_server_addr()='127.0.0.1'::inet")
        ) {
            throw new \RuntimeException('Destino local no autorizado.');
        }
        config(['mail.default' => 'array', 'contabilidad.enviar_correos' => false, 'contabilidad.cheques_enviar_correos' => false]);
        Http::preventStrayRequests();

        Mail::fake();
        Notification::fake();
        Queue::fake();
        Bus::fake();
        if (User::where('activo', true)->whereHas('profile')->count() !== 6) {
            throw new \RuntimeException('Primero valida las seis cuentas locales.');
        }
        DB::transaction(function () {
            DB::selectOne('select pg_advisory_xact_lock(20261230)');
            if (DB::table('clientes')->where('correo', 'demo@cliente.invalid')->exists()) {
                $this->command->info('Escenario existente. Se conserva sin cambios.');
                return;
            }
            $actor = User::role('logistica')->where('activo', true)->sole();
            $seller = User::role('ventas')->where('activo', true)->sole();
            $finance = User::role('contabilidad')->where('activo', true)->sole();
            $bid = User::role('licitacion')->where('activo', true)->sole();
            $request = Request::create('/local/demo', 'POST');
            $request->setUserResolver(fn() => $actor);
            $today = today()->toDateString();
            $due = today()->addDays(30)->toDateString();
            $pen = DB::table('monedas')->where('codigo', 'PEN')->sole()->id;
            $usd = DB::table('monedas')->where('codigo', 'USD')->sole()->id;
            $client = 'DEMO Laboratorio Nube';
            $vendor = 'DEMO Equipos Andinos';
            $customer = DB::table('clientes')->insertGetId([
                'nombre' => $client,
                'ruc' => '20000000000',
                'correo' => 'demo@cliente.invalid',
                'tipo_cliente_id' => DB::table('tipo_clientes')->where('nombre', 'Activo')->sole()->id
            ]);
            $supplier = DB::table('proveedores')->insertGetId([
                'nombre' => $vendor,
                'ruc' => '20000000001',
                'correo' => 'demo@proveedor.invalid',
                'activo' => true,
                'tiene_credito' => true,
                'dias_credito' => 30,
                'moneda_credito_id' => $pen
            ]);
            $quote = [
                'fecha' => $today,
                'cliente_id' => $customer,
                'cliente_nombre' => $client,
                'cliente_ruc' => '20000000000',
                'plantilla_id' => DB::table('plantillas')->min('id'),
                'user_id' => $seller->id,
                'estado_cotizacion_id' => DB::table('estado_cotizaciones')->where('nombre', 'oc_registrada')->sole()->id
            ];
            $sale = Cotizacion::forceCreate($quote + [
                'numero' => 'DEMO-PEN',
                'moneda_id' => $pen,
                'tipo_cambio' => 1,
                'titulo' => 'DEMO Equipamiento',
                'subtotal' => 300,
                'igv' => 54,
                'total' => 354
            ]);
            $offer = Cotizacion::forceCreate([
                'estado_cotizacion_id' => DB::table('estado_cotizaciones')->where('nombre', 'enviada')->sole()->id,
                'numero' => 'DEMO-USD',
                'moneda_id' => $usd,
                'tipo_cambio' => 3.7,
                'titulo' => 'DEMO Renovación',
                'subtotal' => 100,
                'igv' => 18,
                'total' => 118
            ] + $quote);
            $base = [
                'cliente_id' => $customer,
                'cliente_nombre' => $client,
                'cliente_ruc' => '20000000000',
                'cotizacion_id' => $sale->id,
                'user_id' => $seller->id
            ];
            $oc = OcRecibida::forceCreate($base + ['numero' => 'DEMO-OCR', 'fecha_recepcion' => $today]);
            $issued = DB::table('oc_emitidas')->insertGetId($base + [
                'numero' => 'DEMO-OCE',
                'fecha_emision' => $today,
                'proveedor' => $vendor,
                'proveedor_id' => $supplier,
                'moneda' => 'PEN',
                'subtotal' => 200,
                'igv' => 36,
                'total' => 236
            ]);
            $req = RequerimientoCompra::forceCreate([
                'numero' => 'DEMO-REQ',
                'origen_tipo' => 'oc_cliente',
                'oc_recibida_id' => $oc->id,
                'solicitado_por' => $seller->id,
                'estado' => 'comprado'
            ]);
            $purchase = Compra::forceCreate([
                'numero' => 'DEMO-CMP',
                'proveedor_id' => $supplier,
                'oc_emitida_id' => $issued,
                'modalidad' => Compra::MODALIDAD_OC_PROVEEDOR,
                'estado' => Compra::ESTADO_CONFIRMADA,
                'moneda_id' => $pen,
                'fecha_compra' => $today,
                'subtotal_estimado' => 200,
                'total_estimado' => 236,
                'creado_por' => $actor->id
            ]);
            $lines = [];
            $state = DB::table('estado_cotizacion_items')->where('nombre', 'aprobado')->sole()->id;
            foreach (['Monitor', 'Teclado'] as $i => $name) {
                $product = Producto::forceCreate([
                    'nombre' => 'DEMO ' . $name,
                    'codigo' => 'DEMO-' . $i,
                    'sku' => 'DEMO-' . $i,
                    'tipo_producto' => 'stock',
                    'controla_stock' => true,
                    'controla_series' => $i === 0,
                    'stock_actual' => 0,
                    'stock_disponible' => 0,
                    'stock_reservado' => 0,
                    'moneda_id' => $pen
                ]);
                $detail = ['descripcion' => $product->nombre, 'cantidad' => 2, 'unidad_medida' => 'UND'];
                $item = CotizacionItem::forceCreate($detail + [
                    'cotizacion_id' => $sale->id,
                    'producto_id' => $product->id,
                    'costo_unitario' => 50,
                    'precio_venta' => 75,
                    'subtotal' => 150,
                    'orden' => $i + 1,
                    'estado_cotizacion_item_id' => $state
                ]);
                $line = $oc->items()->create([
                    'cotizacion_item_id' => $item->id,
                    'descripcion' => $product->nombre,
                    'cantidad_cotizada' => 2,
                    'cantidad_recibida' => 2,
                    'seleccionado' => true,
                    'comprado' => true
                ]);
                $out = DB::table('oc_emitida_items')->insertGetId($detail + [
                    'oc_emitida_id' => $issued,
                    'cotizacion_item_id' => $item->id,
                    'precio_unitario' => 50,
                    'subtotal' => 100
                ]);
                $need = DB::table('requerimiento_compra_items')->insertGetId([
                    'requerimiento_compra_id' => $req->id,
                    'oc_recibida_item_id' => $line->id,
                    'cotizacion_item_id' => $item->id,
                    'producto_id' => $product->id,
                    'descripcion' => $product->nombre,
                    'cantidad_requerida' => 2,
                    'cantidad_comprada' => 2,
                    'estado' => 'comprado'
                ]);
                $part = CompraItem::forceCreate([
                    'descripcion' => $product->nombre,
                    'cantidad' => 2,
                    'compra_id' => $purchase->id,
                    'oc_emitida_item_id' => $out,
                    'requerimiento_compra_item_id' => $need,
                    'producto_id' => $product->id,
                    'costo_unitario_estimado' => 50,
                    'moneda_id' => $pen
                ]);
                $lines[] = ['compra_item_id' => $part->id, 'cantidad' => 2, 'producto_id' => $product->id, 'moneda_id' => $pen];
            }
            CotizacionItem::forceCreate([
                'cotizacion_id' => $offer->id,
                'descripcion' => 'DEMO Licencia',
                'cantidad' => 1,
                'precio_venta' => 100,
                'subtotal' => 100,
                'estado_cotizacion_item_id' => DB::table('estado_cotizacion_items')->min('id')
            ]);
            $receipts = app(RecepcionCompraService::class);
            $draft = $receipts->crear($purchase, ['items' => $lines], $request);
            $serial = $draft->items()->where('producto_id', $lines[0]['producto_id'])->sole();
            $receipts->confirmar($draft, ['items' => [['recepcion_item_id' => $serial->id, 'series' => ['DEMO-S01', 'DEMO-S02']]]], $request);
            $delivery = app(OcAtencionService::class);
            $partial = $delivery->crear($oc, ['items' => [['oc_recibida_item_id' => $line->id, 'cantidad' => 1]]], $request);
            $request->files->set('evidencia_entrega', \Illuminate\Http\UploadedFile::fake()->createWithContent('DEMO.txt', 'Entrega parcial ficticia'));
            $delivery->confirmar($partial, ['receptor_entrega' => 'DEMO Local', 'lugar_entrega' => 'Almacén DEMO'], $request);

            $cxp = app(CuentaPorPagarService::class);
            $cxc = app(CuentaPorCobrarService::class);
            foreach (['compra' => 200, 'venta' => 75, 'gasto' => 20] as $type => $net) {
                $links = match ($type) {
                    'compra' => ['compra_id' => $purchase->id],
                    'venta' => ['oc_recibida_id' => $oc->id],
                    'gasto' => ['categoria_gasto' => 'otros', 'proveedor_id' => $supplier],
                };
                $amount = round($net * 1.18, 2);
                $invoice = app(ComprobanteService::class)->crear($links + [
                    'tipo_operacion' => $type,
                    'tipo_comprobante' => 'factura',
                    'serie' => 'FD0' . ($type === 'venta' ? '1' : '2'),
                    'numero' => '90000' . $net,
                    'fecha_emision' => $today,
                    'emisor_nombre' => $type === 'venta' ? 'DEMO Local' : $vendor,
                    'emisor_ruc' => $type === 'venta' ? '20000000002' : '20000000001',
                    'fecha_vencimiento' => $due,
                    'moneda_id' => $pen,
                    'subtotal' => $net,
                    'igv' => $amount - $net,
                    'total' => $amount,
                    'items' => [['descripcion' => 'DEMO ' . $type, 'cantidad' => 1, 'valor_unitario' => $net, 'igv' => $amount - $net, 'total' => $amount]],
                ], $finance->id);
                if ($type === 'venta') {
                    $account = $cxc->crearDesdeComprobante($invoice, [], $finance->id);
                    $account->forceFill(['cuotas_explicitas' => [
                        ['numero' => 1, 'importe' => 44.25, 'vencimiento' => today()->addDays(15)->toDateString()],
                        ['numero' => 2, 'importe' => 44.25, 'vencimiento' => $due],
                    ]])->save();
                    $cxc->registrarCobro($account, ['monto' => 20, 'asignaciones_cuotas' => [['cuota' => 1, 'monto' => 20]]], $finance->id);
                } elseif ($type === 'compra') {
                    $payable = $cxp->crearDesdeComprobante($invoice, [], $finance->id);
                    $cxp->registrarPago($payable, ['monto' => 36, 'metodo_pago' => 'transferencia'], $finance->id);
                    $payment = Request::create('/local/cheque', 'POST', [
                        'banco_id' => DB::table('bancos')->min('id'),
                        'numero' => 'DEMO-001',
                        'monto' => 200,
                        'fecha_emision' => $today,
                        'fecha_cheque' => $due,
                        'aplicaciones' => [['cuenta_por_pagar_id' => $payable->id, 'monto_aplicado' => 200]]
                    ]);
                    $payment->setUserResolver(fn() => $finance);
                    app(ChequeController::class)->store($payment);
                }
            }
            DB::table('licitaciones')->insert(['empresa' => $client, 'requerimiento' => 'DEMO Renovación', 'vigencia' => $due, 'ejecutivo_id' => $bid->id]);
            $service = ['cliente_id' => $customer, 'empresa' => $client, 'renovacion_programada' => false, 'fecha_inicio' => $today, 'moneda_id' => $usd];
            DB::table('licencias')->insert($service + ['producto' => 'DEMO Licencia', 'fecha_renovacion' => today()->addYear()->toDateString()]);
            DB::table('hostings')->insert($service + ['dominio' => 'demo.invalid', 'plan' => 'DEMO', 'fecha_renovacion' => today()->addMonths(6)->toDateString()]);
        });
    }
}
