<?php

use App\Models\Cliente;
use App\Models\Cotizacion;
use App\Models\CotizacionItem;
use App\Models\EstadoCotizacion;
use App\Models\EstadoCotizacionItem;
use App\Models\InventarioMovimiento;
use App\Models\Moneda;
use App\Models\OcRecibida;
use App\Models\Plantilla;
use App\Models\Plataforma;
use App\Models\Producto;
use App\Models\ProductoSerie;
use App\Models\TipoCliente;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

test('notifica una transición referencial de disponibilidad sin reservar ni marcar entrega', function () {
    $base = crearBaseAtencionConSeries();
    Sanctum::actingAs($base['ventas']);
    $this->postJson('/api/oc-recibidas', [
        'cotizacion_id' => $base['cotizacion']->id,
        'fecha_recepcion' => '2026-08-12',
        'items' => [[
            'cotizacion_item_id' => $base['item']->id,
            'seleccionado' => true,
            'cantidad_recibida' => 4,
        ]],
    ])->assertCreated();
    $orden = OcRecibida::query()->firstOrFail();
    $this->assertFalse((bool) $orden->disponibilidad_referencial);
    $reservado = $base['producto']->fresh()->stock_reservado;
    $inventario = app(\App\Services\InventarioService::class);
    $inventario->registrarEntrada(productoId: $base['producto']->id, cantidad: 4, series: [
        'DISP-01', 'DISP-02', 'DISP-03', 'DISP-04',
    ]);

    $evaluador = app(\App\Services\DisponibilidadOcService::class);
    $evaluador->evaluar($orden->id);
    $evaluador->evaluar($orden->id);
    $this->assertTrue((bool) $orden->fresh()->disponibilidad_referencial);
    $this->assertSame($reservado, $base['producto']->fresh()->stock_reservado);
    $this->assertNotSame(OcRecibida::ESTADO_ATENDIDO, $orden->fresh()->estado);
    $avisos = $base['ventas']->notifications()->get()->filter(fn ($aviso) => ($aviso->data['action'] ?? null) === 'oc_disponibilidad_referencial');
    expect($avisos)->toHaveCount(1);
});

test('logistica registra atenciones parciales con series y salida kardex idempotente', function () {
    Storage::fake('local');
    $entrega = fn () => [
        '_method' => 'PATCH', 'fecha_entrega' => '2026-08-12T10:30',
        'receptor_entrega' => 'Receptor de prueba', 'lugar_entrega' => 'Almacén del cliente',
        'evidencia_entrega' => UploadedFile::fake()->create('cargo.pdf', 20, 'application/pdf'),
    ];
    $base = crearBaseAtencionConSeries();

    Sanctum::actingAs($base['ventas']);

    $this->postJson('/api/oc-recibidas', [
        'cotizacion_id' => $base['cotizacion']->id,
        'fecha_recepcion' => '2026-08-12',
        'items' => [[
            'cotizacion_item_id' => $base['item']->id,
            'seleccionado' => true,
            'cantidad_recibida' => 3,
        ]],
    ])->assertCreated();

    $oc = OcRecibida::with('items')->firstOrFail();
    expect((bool) $oc->items->first()->comprado)->toBeTrue();

    Sanctum::actingAs($base['logistica']);

    $atencion = $this->postJson("/api/oc-recibidas/{$oc->id}/atenciones", [
        'items' => [[
            'oc_recibida_item_id' => $oc->items->first()->id,
            'cantidad' => 2,
            'producto_serie_ids' => [$base['series'][0]->id, $base['series'][1]->id],
        ]],
    ])
        ->assertCreated()
        ->assertJsonPath('atencion.estado', 'preparando')
        ->json('atencion');

    $this->patchJson("/api/oc-atenciones/{$atencion['id']}/confirmar")
        ->assertUnprocessable();

    $this->post("/api/oc-atenciones/{$atencion['id']}/confirmar", $entrega())
        ->assertOk()
        ->assertJsonPath('atencion.receptor_entrega', 'Receptor de prueba')
        ->assertJsonPath('atencion.estado', 'entregado')
        ->assertJsonPath('atencion.items.0.estado', 'entregado');

    $movimientosSalida = InventarioMovimiento::query()
        ->where('referencia_tipo', 'oc_atencion')
        ->where('referencia_id', $atencion['id'])
        ->count();

    expect($movimientosSalida)->toBe(1);
    expect($base['producto']->refresh()->stock_actual)->toBe('1.00');
    expect($base['producto']->stock_reservado)->toBe('1.00');
    expect($base['producto']->stock_disponible)->toBe('0.00');
    expect($oc->refresh()->estado)->toBe('por_entrega');
    expect($oc->estado_logistico)->toBe('parcial');
    expect((bool) $oc->items()->first()->entregado)->toBeFalse();

    $this->patchJson("/api/oc-atenciones/{$atencion['id']}/confirmar")
        ->assertOk()
        ->assertJsonPath('atencion.estado', 'entregado');

    expect(InventarioMovimiento::query()
        ->where('referencia_tipo', 'oc_atencion')
        ->where('referencia_id', $atencion['id'])
        ->count())->toBe(1);

    $this->postJson("/api/oc-recibidas/{$oc->id}/atenciones", [
        'items' => [[
            'oc_recibida_item_id' => $oc->items()->first()->id,
            'cantidad' => 1,
            'producto_serie_ids' => [$base['series'][0]->id],
        ]],
    ])->assertUnprocessable();

    $segunda = $this->postJson("/api/oc-recibidas/{$oc->id}/atenciones", [
        'items' => [[
            'oc_recibida_item_id' => $oc->items()->first()->id,
            'cantidad' => 1,
            'producto_serie_ids' => [$base['series'][2]->id],
        ]],
    ])
        ->assertCreated()
        ->json('atencion');

    $this->post("/api/oc-atenciones/{$segunda['id']}/confirmar", $entrega())
        ->assertOk()
        ->assertJsonPath('atencion.estado', 'entregado');

    expect($base['producto']->refresh()->stock_actual)->toBe('0.00');
    expect($base['producto']->stock_reservado)->toBe('0.00');
    expect($oc->refresh()->estado)->toBe('atendido');
    expect($oc->estado_logistico)->toBe('entregado');
    expect((bool) $oc->items()->first()->entregado)->toBeTrue();
});

/**
 * @return array<string, mixed>
 */
function crearBaseAtencionConSeries(): array
{
    test()->seed(RoleSeeder::class);

    $estadoAprobada = EstadoCotizacion::create(['nombre' => 'aprobada']);
    $estadoItem = EstadoCotizacionItem::create(['nombre' => 'pendiente']);
    $moneda = Moneda::create(['codigo' => 'PEN', 'simbolo' => 'S/']);
    $plantilla = Plantilla::create([
        'nombre' => 'WILLATEC SOLES',
        'incluye_igv' => false,
        'formato_pdf' => 'willatec-soles',
        'activo' => true,
    ]);
    $plataforma = Plataforma::create(['nombre' => 'correo']);
    $tipoCliente = TipoCliente::create(['nombre' => 'Activo']);
    $cliente = Cliente::create([
        'nombre' => 'Cliente Atencion',
        'ruc' => '12345678901',
        'correo' => 'cliente@example.com',
        'tipo_cliente_id' => $tipoCliente->id,
        'plantilla_id' => $plantilla->id,
    ]);

    $ventas = User::factory()->create();
    $ventas->assignRole('ventas');
    $ventas->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('ordenes_compra.crear', 'web'));

    $logistica = User::factory()->create();
    $logistica->assignRole('logistica');
    $logistica->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('ordenes_compra.atenciones', 'web'));

    $producto = Producto::create([
        'nombre' => 'Laptop serializada',
        'sku' => 'SER-001',
        'codigo' => 'SER-001',
        'tipo_producto' => 'stock',
        'controla_stock' => true,
        'stock_actual' => 3,
        'stock_reservado' => 0,
        'stock_disponible' => 3,
        'stock' => 3,
        'activo' => true,
        'costo_unitario' => 100,
        'costo_promedio' => 100,
        'valor_stock' => 300,
        'moneda_id' => $moneda->id,
    ]);

    $series = collect(['SER-A', 'SER-B', 'SER-C'])
        ->map(fn (string $serie) => ProductoSerie::create([
            'producto_id' => $producto->id,
            'serie' => $serie,
            'estado' => ProductoSerie::ESTADO_DISPONIBLE,
            'fecha_ingreso' => '2026-08-01',
            'moneda_id' => $moneda->id,
            'costo_unitario' => 100,
        ]))
        ->values();

    $cotizacion = Cotizacion::create([
        'numero' => 'COT-AT-001',
        'fecha' => '2026-08-12',
        'validez_dias' => 10,
        'forma_pago' => 'AL CONTADO',
        'tipo_cambio' => 1,
        'titulo' => 'Cotizacion atencion',
        'modo_distribucion' => 'POR_ITEM',
        'moneda_id' => $moneda->id,
        'subtotal' => 300,
        'igv' => 54,
        'total' => 354,
        'ganancia' => 50,
        'total_gasto' => 250,
        'cliente_id' => $cliente->id,
        'plantilla_id' => $plantilla->id,
        'estado_cotizacion_id' => $estadoAprobada->id,
        'user_id' => $ventas->id,
        'plataforma_id' => $plataforma->id,
        'cliente_nombre' => $cliente->nombre,
        'cliente_ruc' => $cliente->ruc,
        'cliente_contacto' => 'Compras',
        'cliente_correo' => $cliente->correo,
    ]);

    $item = CotizacionItem::create([
        'cotizacion_id' => $cotizacion->id,
        'producto_id' => $producto->id,
        'descripcion' => $producto->nombre,
        'cantidad' => 3,
        'codigo' => $producto->codigo,
        'unidad_medida' => 'UND',
        'costo_base' => 100,
        'costo_unitario' => 100,
        'margen' => 20,
        'precio_venta' => 140,
        'subtotal' => 420,
        'costo_total' => 300,
        'ganancia' => 120,
        'orden' => 1,
        'tipo' => 'producto',
        'estado_cotizacion_item_id' => $estadoItem->id,
    ]);

    return [
        'ventas' => $ventas,
        'logistica' => $logistica,
        'producto' => $producto,
        'series' => $series,
        'cotizacion' => $cotizacion,
        'item' => $item,
    ];
}

test('oculta importes anidados en logística y conserva datos operativos y paginación', function () {
    $middleware = new \App\Http\Middleware\OcultarDatosFinancierosLogisticos;
    $usuario = new class
    {
        public bool $contabilidad = false;

        public function can(string $permiso): bool
        {
            return $this->contabilidad && $permiso === 'contabilidad';
        }
    };
    $solicitud = \Illuminate\Http\Request::create('/api/oc-atenciones');
    $solicitud->setUserResolver(fn () => $usuario);
    $respuesta = fn () => response()->json(['total' => 1, 'current_page' => 1, 'per_page' => 10, 'data' => [[
        'producto' => ['valor_movimiento' => 120, 'stock_disponible' => 2],
        'cotizacion_item' => ['precio_venta' => 300, 'cantidad' => 2, 'importacion_calculo' => ['total' => 120]],
    ]]]);
    $logistica = $middleware->handle($solicitud, $respuesta)->getData(true);
    expect($logistica['total'])->toBe(1)
        ->and($logistica['data'][0]['producto'])->toBe(['stock_disponible' => 2])
        ->and($logistica['data'][0]['cotizacion_item'])->toBe(['cantidad' => 2]);
    $usuario->contabilidad = true;
    expect($middleware->handle($solicitud, $respuesta)->getData(true))->toBe($respuesta()->getData(true));
});

test('la disponibilidad sin series considera la reserva propia y vuelve a insuficiente al liberarla', function () {
    $base = crearBaseAtencionConSeries();
    $producto = $base['producto'];
    $producto->update(['controla_series' => false]);
    $inventario = app(\App\Services\InventarioService::class);
    $inventario->registrarEntrada(productoId: $producto->id, cantidad: 4);
    Sanctum::actingAs($base['ventas']);
    $this->postJson('/api/oc-recibidas', [
        'cotizacion_id' => $base['cotizacion']->id,
        'fecha_recepcion' => '2026-08-12',
        'items' => [[
            'cotizacion_item_id' => $base['item']->id, 'seleccionado' => true, 'cantidad_recibida' => 4,
        ]],
    ])->assertCreated();
    $orden = OcRecibida::query()->firstOrFail();
    $evaluador = app(\App\Services\DisponibilidadOcService::class);
    expect((float) $producto->fresh()->stock_disponible)->toBeLessThan(4.0);
    $evaluador->evaluar($orden->id);
    expect((bool) $orden->fresh()->disponibilidad_referencial)->toBeTrue();

    // Simula una salida posterior que deja el inventario sin la reserva.
    $producto->fresh()->update(['stock_actual' => 0, 'stock_reservado' => 0, 'stock_disponible' => 0]);
    $evaluador->evaluar($orden->id);
    expect((bool) $orden->fresh()->disponibilidad_referencial)->toBeFalse();
});


test('dos órdenes compiten sin apropiarse de la reserva ajena', function (bool $serializado) {
    $base = crearBaseAtencionConSeries();
    $producto = $base['producto'];
    $producto->update(['controla_series' => $serializado]);
    $segundaCotizacion = $base['cotizacion']->replicate();
    $segundaCotizacion->numero = 'COT-AT-002';
    $segundaCotizacion->save();
    $segundoItem = $base['item']->replicate();
    $segundoItem->cotizacion_id = $segundaCotizacion->id;
    $segundoItem->save();

    Sanctum::actingAs($base['ventas']);
    foreach ([$base['item'], $segundoItem] as $item) {
        $this->postJson('/api/oc-recibidas', [
            'cotizacion_id' => $item->cotizacion_id,
            'fecha_recepcion' => '2026-08-12',
            'items' => [[
                'cotizacion_item_id' => $item->id, 'seleccionado' => true, 'cantidad_recibida' => 3,
            ]],
        ])->assertCreated();
    }

    [$primera, $segunda] = OcRecibida::query()->orderBy('id')->get()->all();
    $evaluador = app(\App\Services\DisponibilidadOcService::class);
    $evaluador->evaluar($primera->id);
    $evaluador->evaluar($segunda->id);
    expect((bool) $primera->fresh()->disponibilidad_referencial)->toBeTrue()
        ->and((bool) $segunda->fresh()->disponibilidad_referencial)->toBeFalse()
        ->and((float) $producto->fresh()->stock_reservado)->toBe(3.0)
        ->and((float) $producto->fresh()->stock_disponible)->toBe(0.0);

    Sanctum::actingAs($base['logistica']);
    $this->postJson("/api/oc-recibidas/{$segunda->id}/atenciones", [
        'items' => [['oc_recibida_item_id' => $segunda->items()->firstOrFail()->id, 'cantidad' => 1]],
    ])->assertUnprocessable();
    $this->assertDatabaseMissing('inventario_movimientos', ['tipo_movimiento' => 'salida']);
})->with(['con series' => [true], 'sin series' => [false]]);

test('prepara desde el producto externo ya ingresado sin modificar la cotización ni adelantar entrega', function (bool $conSeries) {
    $base = crearBaseAtencionConSeries();
    $producto = $base['producto'];
    if (! $conSeries) {
        $base['series']->each->delete();
    }
    $producto->update(['controla_series' => $conSeries]);
    $externo = \App\Models\ProductoExterno::create([
        'descripcion' => 'Articulo externo pendiente de ingreso', 'moneda_id' => $producto->moneda_id,
    ]);
    $base['item']->update(['producto_id' => null, 'producto_externo_id' => $externo->id]);
    $base['ventas']->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('ordenes_compra.consultar', 'web'));
    Sanctum::actingAs($base['ventas']);
    $this->postJson('/api/oc-recibidas', [
        'cotizacion_id' => $base['cotizacion']->id, 'fecha_recepcion' => '2026-08-12',
        'items' => [['cotizacion_item_id' => $base['item']->id, 'seleccionado' => true, 'cantidad_recibida' => 3]],
    ])->assertCreated();
    $orden = OcRecibida::query()->firstOrFail();
    $linea = $orden->items()->firstOrFail();
    $externo->update(['producto_id' => $producto->id]);
    $servicio = app(\App\Services\RequerimientoCompraService::class);
    // Aislar el saldo físico de las solicitudes creadas automáticamente al registrar la OC.
    \App\Models\RequerimientoCompra::where('oc_recibida_id', $orden->id)->update(['estado' => \App\Models\RequerimientoCompra::ESTADO_CANCELADO]);
    expect($servicio->calcularFaltantesOc($orden->fresh()))->toBeEmpty();
    $producto->update(['stock_disponible' => 1, 'stock_reservado' => 2]);
    $faltantes = $servicio->calcularFaltantesOc($orden->fresh());
    expect($faltantes)->toHaveCount(1)
        ->and($faltantes->first()['cantidad_faltante'])->toBe(2.0);
    $producto->update(['stock_disponible' => 3, 'stock_reservado' => 0]);
    $this->getJson("/api/oc-recibidas/{$orden->id}")->assertOk()
        ->assertJsonPath('items.0.producto_inventario_id', $producto->id)
        ->assertJsonPath('items.0.stock_cubierto', true)
        ->assertJsonPath('items.0.cantidad_preparable', 3)
        ->assertJsonCount($conSeries ? 3 : 0, 'items.0.cotizacion_item.producto.series');
    expect((float) $producto->fresh()->stock_reservado)->toBe(0.0)
        ->and($base['item']->fresh()->producto_id)->toBeNull();

    Sanctum::actingAs($base['logistica']);
    $url = "/api/oc-recibidas/{$orden->id}/atenciones";
    $datos = ['oc_recibida_item_id' => $linea->id, 'cantidad' => 3];
    if ($conSeries) {
        $this->postJson($url, ['items' => [$datos]])->assertUnprocessable();
        expect((float) $producto->fresh()->stock_reservado)->toBe(0.0);
        $datos['producto_serie_ids'] = $base['series']->pluck('id')->all();
    }
    $this->postJson($url, ['items' => [$datos]])->assertCreated();
    expect($servicio->calcularFaltantesOc($orden->fresh()))->toBeEmpty();
    expect($linea->fresh()->comprado)->toBeTrue()
        ->and($linea->fresh()->entregado)->toBeFalse()
        ->and((float) $producto->fresh()->stock_reservado)->toBe(3.0)
        ->and((float) $producto->fresh()->stock_actual)->toBe(3.0);
    $this->postJson($url, ['items' => [$datos]])->assertUnprocessable();
    $this->assertDatabaseMissing('inventario_movimientos', ['tipo_movimiento' => 'salida']);
})->with([true, false]);

test('distingue una reserva parcial de la cobertura completa y solo reserva el faltante', function () {
    $base = crearBaseAtencionConSeries();
    $producto = $base['producto'];
    $producto->update(['controla_series' => true]);
    $base['ventas']->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('ordenes_compra.consultar', 'web'));
    Sanctum::actingAs($base['ventas']);
    $this->postJson('/api/oc-recibidas', [
        'cotizacion_id' => $base['cotizacion']->id, 'fecha_recepcion' => '2026-08-12',
        'items' => [['cotizacion_item_id' => $base['item']->id, 'seleccionado' => true, 'cantidad_recibida' => 4]],
    ])->assertCreated();
    $orden = OcRecibida::query()->firstOrFail();
    $item = $orden->items()->firstOrFail();
    $this->getJson("/api/oc-recibidas/{$orden->id}")->assertOk()
        ->assertJsonPath('items.0.stock_cubierto', false)
        ->assertJsonPath('items.0.cantidad_preparable', 3);
    app(\App\Services\InventarioService::class)->registrarEntrada(productoId: $producto->id, cantidad: 1, series: ['SER-NUEVA']);
    $this->getJson("/api/oc-recibidas/{$orden->id}")->assertOk()
        ->assertJsonPath('items.0.stock_cubierto', true)->assertJsonPath('items.0.cantidad_preparable', 4);
    Sanctum::actingAs($base['logistica']);
    $this->postJson("/api/oc-recibidas/{$orden->id}/atenciones", ['items' => [[
        'oc_recibida_item_id' => $item->id, 'cantidad' => 4,
        'producto_serie_ids' => $producto->series()->pluck('id')->all(),
    ]]])->assertCreated();
    expect((float) $producto->fresh()->stock_reservado)->toBe(4.0)
        ->and((float) $producto->fresh()->stock_actual)->toBe(4.0)
        ->and($item->fresh()->entregado)->toBeFalse();
});
