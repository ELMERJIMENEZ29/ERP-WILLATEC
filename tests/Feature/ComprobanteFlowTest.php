<?php

use App\Models\Cliente;
use App\Models\Compra;
use App\Models\CompraItem;
use App\Models\Comprobante;
use App\Models\InventarioMovimiento;
use App\Models\Moneda;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\TipoCliente;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

test('registra comprobante de compra sin afectar stock ni kardex', function () {
    $base = crearBaseComprobanteFase6();

    Sanctum::actingAs($base['contabilidad']);

    $stockAntes = (float) $base['producto']->fresh()->stock_actual;
    $movimientosAntes = InventarioMovimiento::query()->count();

    $response = $this->postJson('/api/contabilidad/comprobantes', [
        'tipo_operacion' => Comprobante::TIPO_OPERACION_COMPRA,
        'compra_id' => $base['compra']->id,
        'proveedor_id' => $base['proveedor']->id,
        'emisor_ruc' => $base['proveedor']->ruc,
        'emisor_nombre' => $base['proveedor']->nombre,
        'receptor_ruc' => '20600000001',
        'receptor_nombre' => 'Willatec S.A.C.',
        'tipo_comprobante' => 'factura',
        'serie' => 'F001',
        'numero' => '123',
        'fecha_emision' => '2026-08-13',
        'moneda_id' => $base['moneda']->id,
        'subtotal' => 100,
        'igv' => 18,
        'total' => 118,
        'items' => [
            [
                'compra_item_id' => $base['compraItem']->id,
                'producto_id' => $base['producto']->id,
                'descripcion' => 'Laptop comprobante',
                'cantidad' => 1,
                'valor_unitario' => 100,
                'subtotal' => 100,
                'igv' => 18,
                'total' => 118,
            ],
        ],
    ])
        ->assertCreated()
        ->assertJsonPath('tipo_operacion', Comprobante::TIPO_OPERACION_COMPRA)
        ->assertJsonPath('estado', Comprobante::ESTADO_REGISTRADO)
        ->assertJsonPath('items.0.descripcion', 'Laptop comprobante');

    expect($response->json('id'))->not->toBeNull();
    expect((float) $base['producto']->fresh()->stock_actual)->toBe($stockAntes);
    expect(InventarioMovimiento::query()->count())->toBe($movimientosAntes);
});

test('bloquea comprobantes duplicados por emisor tipo serie y numero', function () {
    $base = crearBaseComprobanteFase6();

    Sanctum::actingAs($base['contabilidad']);

    $payload = [
        'tipo_operacion' => Comprobante::TIPO_OPERACION_COMPRA,
        'compra_id' => $base['compra']->id,
        'proveedor_id' => $base['proveedor']->id,
        'emisor_ruc' => $base['proveedor']->ruc,
        'tipo_comprobante' => 'factura',
        'serie' => 'F001',
        'numero' => '124',
        'total' => 50,
        'items' => [
            [
                'descripcion' => 'Servicio duplicado',
                'cantidad' => 1,
                'total' => 50,
            ],
        ],
    ];

    $this->postJson('/api/contabilidad/comprobantes', $payload)
        ->assertCreated();

    $this->postJson('/api/contabilidad/comprobantes', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('numero');
});

test('permite comprobantes de venta vinculados a cliente sin crear cuentas ni inventario', function () {
    $base = crearBaseComprobanteFase6();

    Sanctum::actingAs($base['contabilidad']);

    $stockAntes = (float) $base['producto']->fresh()->stock_actual;
    $movimientosAntes = InventarioMovimiento::query()->count();

    $this->postJson('/api/contabilidad/comprobantes', [
        'tipo_operacion' => Comprobante::TIPO_OPERACION_VENTA,
        'cliente_id' => $base['cliente']->id,
        'emisor_ruc' => '20600000001',
        'emisor_nombre' => 'Willatec S.A.C.',
        'receptor_ruc' => $base['cliente']->ruc,
        'receptor_nombre' => $base['cliente']->nombre,
        'tipo_comprobante' => 'factura',
        'serie' => 'F002',
        'numero' => '900',
        'moneda_id' => $base['moneda']->id,
        'total' => 250,
        'items' => [
            [
                'producto_id' => $base['producto']->id,
                'descripcion' => 'Venta referencial',
                'cantidad' => 1,
                'valor_unitario' => 250,
                'total' => 250,
            ],
        ],
    ])
        ->assertCreated()
        ->assertJsonPath('tipo_operacion', Comprobante::TIPO_OPERACION_VENTA);

    expect((float) $base['producto']->fresh()->stock_actual)->toBe($stockAntes);
    expect(InventarioMovimiento::query()->count())->toBe($movimientosAntes);
});

test('anular comprobante es idempotente y no elimina el registro', function () {
    $base = crearBaseComprobanteFase6();

    Sanctum::actingAs($base['contabilidad']);

    $response = $this->postJson('/api/contabilidad/comprobantes', [
        'tipo_operacion' => Comprobante::TIPO_OPERACION_COMPRA,
        'compra_id' => $base['compra']->id,
        'proveedor_id' => $base['proveedor']->id,
        'emisor_ruc' => $base['proveedor']->ruc,
        'tipo_comprobante' => 'factura',
        'serie' => 'F001',
        'numero' => '125',
        'total' => 50,
        'items' => [
            [
                'descripcion' => 'Servicio para anular',
                'cantidad' => 1,
                'total' => 50,
            ],
        ],
    ])->assertCreated();

    $id = $response->json('id');

    $this->patchJson("/api/contabilidad/comprobantes/{$id}/anular")
        ->assertOk()
        ->assertJsonPath('estado', Comprobante::ESTADO_ANULADO);

    $this->patchJson("/api/contabilidad/comprobantes/{$id}/anular")
        ->assertOk()
        ->assertJsonPath('estado', Comprobante::ESTADO_ANULADO);

    expect(Comprobante::query()->count())->toBe(1);
});

test('ventas no puede acceder a comprobantes contables', function () {
    crearBaseComprobanteFase6();

    $ventas = User::factory()->create();
    $ventas->assignRole('ventas');

    Sanctum::actingAs($ventas);

    $this->getJson('/api/contabilidad/comprobantes')
        ->assertForbidden();
});

test('reclasifica el mismo comprobante solo cuando un administrador autorizado aprueba', function () {
    $base = crearBaseComprobanteFase6();
    $permisoConsulta = \Spatie\Permission\Models\Permission::findOrCreate('contabilidad.comprobantes', 'web');
    $permisoAprobacion = \Spatie\Permission\Models\Permission::findOrCreate('contabilidad.comprobantes.transferencias.aprobar', 'web');
    $base['contabilidad']->givePermissionTo($permisoConsulta);
    $admin = User::factory()->create();
    $admin->assignRole('admin')->givePermissionTo($permisoConsulta);

    $comprobante = Comprobante::create([
        'tipo_operacion' => 'compra', 'tipo_comprobante' => '01', 'serie' => 'F901', 'numero' => '100',
        'fecha_emision' => '2026-12-16', 'estado' => Comprobante::ESTADO_REGISTRADO,
        'compra_id' => $base['compra']->id, 'moneda_id' => $base['moneda']->id, 'total' => 118,
    ]);
    $cuenta = app(\App\Services\CuentaPorPagarService::class)->crearDesdeComprobante($comprobante);
    $cuotas = [['numero' => 1, 'importe' => 118, 'vencimiento' => '2027-01-16']];
    $cuenta->forceFill(['cuotas_explicitas' => $cuotas])->save();
    app(\App\Services\CuentaPorPagarService::class)->registrarPago($cuenta, [
        'monto' => 18, 'asignaciones_cuotas' => [['cuota' => 1, 'monto' => 18]],
    ]);
    $pago = $cuenta->pagos()->firstOrFail();
    $disk = \Illuminate\Support\Facades\Storage::fake('local');
    $rutaConstancia = 'constancias-financieras/transferencia.pdf';
    $disk->put($rutaConstancia, '%PDF-1.4');
    $pago->forceFill(['constancia_path' => $rutaConstancia])->save();
    $url = "/api/contabilidad/comprobantes/{$comprobante->id}/transferencias";
    Sanctum::actingAs($base['contabilidad']);
    $motivo = ['motivo' => 'Clasificación administrativa solicitada'];
    $id = $this->postJson($url, $motivo)->assertCreated()->assertJsonPath('estado', 'pendiente')->json('id');
    $this->postJson($url, $motivo)->assertCreated()->assertJsonPath('id', $id);
    expect($comprobante->fresh()->tipo_operacion)->toBe('compra');

    Sanctum::actingAs($admin);
    $this->patchJson("{$url}/{$id}", ['estado' => 'aprobada'])->assertForbidden();
    $admin->givePermissionTo($permisoAprobacion);
    Sanctum::actingAs($admin->fresh());
    $this->patchJson("{$url}/{$id}", ['estado' => 'aprobada'])->assertOk();
    $this->patchJson("{$url}/{$id}", ['estado' => 'aprobada'])->assertOk();
    expect($comprobante->fresh()->tipo_operacion)->toBe('gasto')
        ->and($comprobante->fresh()->compra_id)->toBe($base['compra']->id)
        ->and((float) $comprobante->fresh()->total)->toBe(118.0);
    $cuenta->refresh();
    expect($cuenta->comprobante_id)->toBe($comprobante->id)
        ->and($cuenta->cuotas_explicitas)->toBe($cuotas)
        ->and((float) $cuenta->saldo)->toBe(100.0)
        ->and($pago->fresh()->constancia_path)->toBe($rutaConstancia)
        ->and($pago->fresh()->asignaciones_cuotas[0]['cuota'])->toBe(1);
    $disk->assertExists($rutaConstancia);
});

test('estima SUNAT con importes del periodo y conversión USD sin cambiar comprobantes', function () {
    $base = crearBaseComprobanteFase6();
    $usd = Moneda::create(['codigo' => 'USD', 'simbolo' => '$']);
    foreach ([
        ['venta', $usd->id, 330, '2026-12-02', 'registrado'],
        ['compra', $base['moneda']->id, 120, '2026-12-02', 'registrado'],
        ['gasto', $base['moneda']->id, 30, '2026-12-02', 'registrado'],
        ['venta', $usd->id, 330, '2026-11-02', 'registrado'],
        ['venta', $usd->id, 330, '2026-12-02', 'anulado'],
    ] as $indice => [$tipo, $moneda, $total, $fecha, $estado]) {
        Comprobante::create([
            'tipo_operacion' => $tipo, 'tipo_comprobante' => '01', 'serie' => 'F900', 'numero' => (string) $indice,
            'fecha_emision' => $fecha, 'estado' => $estado, 'moneda_id' => $moneda, 'total' => $total,
        ]);
    }
    $resultado = app(\App\Services\EstimacionSunatService::class)->calcular(2026, 12, 3.30);
    expect($resultado['totales']['venta'])->toEqual(1089)
        ->and($resultado['resultado'])->toEqual(143.24)
        ->and($resultado['convertidos'])->toBe(1)
        ->and((float) Comprobante::query()->where('numero', '0')->value('total'))->toBe(330.0);
});

test('registra un gasto manual sin vencimiento y luego completa su cuenta por pagar', function () {
    $base = crearBaseComprobanteFase6();
    Sanctum::actingAs($base['contabilidad']);
    $ruta = '/api/contabilidad/comprobantes';
    $comprobante = $this->postJson("{$ruta}/manual", [
        'tipo_operacion' => 'gasto', 'categoria_gasto' => 'servicios',
        'tipo_comprobante' => '01', 'serie' => 'F905', 'numero' => '44',
        'fecha_emision' => '2026-12-16', 'vencimiento_pendiente' => true,
        'moneda_id' => $base['moneda']->id, 'subtotal' => 100, 'igv' => 18, 'total' => 118,
    ])->assertCreated()->assertJsonPath('fecha_vencimiento', null)->json();
    $cuenta = \App\Models\CuentaPorPagar::query()->where('comprobante_id', $comprobante['id'])->firstOrFail();
    expect($cuenta->fecha_vencimiento)->toBeNull();
    $this->patchJson("{$ruta}/{$comprobante['id']}/vencimiento", ['fecha_vencimiento' => '2027-01-10'])
        ->assertOk()->assertJsonPath('fecha_vencimiento', '2027-01-10');
    expect($cuenta->fresh()->fecha_vencimiento->toDateString())->toBe('2027-01-10');
    $this->patchJson("{$ruta}/{$comprobante['id']}/vencimiento", ['fecha_vencimiento' => '2027-02-01'])
        ->assertUnprocessable();
});

function crearBaseComprobanteFase6(): array
{
    test()->seed(RoleSeeder::class);

    $moneda = Moneda::create([
        'codigo' => 'PEN',
        'simbolo' => 'S/',
    ]);

    $contabilidad = User::factory()->create();
    $contabilidad->assignRole('contabilidad');
    $contabilidad->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('contabilidad.comprobantes', 'web'));

    $proveedor = Proveedor::create([
        'nombre' => 'Proveedor Comprobantes',
        'ruc' => '20123456789',
        'activo' => true,
    ]);

    $tipoCliente = TipoCliente::create([
        'nombre' => 'Activo',
    ]);

    $cliente = Cliente::create([
        'nombre' => 'Cliente Comprobantes',
        'ruc' => '20999999999',
        'correo' => 'cliente@test.local',
        'estado' => 'activo',
        'tipo_cliente_id' => $tipoCliente->id,
        'moneda_id' => $moneda->id,
    ]);

    $producto = Producto::create([
        'nombre' => 'Laptop Comprobantes',
        'sku' => 'COMP-F6-001',
        'codigo' => 'COMP-F6-001',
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

    $compra = Compra::create([
        'numero' => 'CMP-F6-001',
        'proveedor_id' => $proveedor->id,
        'modalidad' => Compra::MODALIDAD_DIRECTA,
        'estado' => Compra::ESTADO_CONFIRMADA,
        'fecha_compra' => '2026-08-13',
        'moneda_id' => $moneda->id,
        'creado_por' => $contabilidad->id,
    ]);

    $compraItem = CompraItem::create([
        'compra_id' => $compra->id,
        'producto_id' => $producto->id,
        'descripcion' => $producto->nombre,
        'cantidad' => 1,
        'cantidad_recibida' => 0,
        'costo_unitario_estimado' => 100,
        'moneda_id' => $moneda->id,
        'estado' => CompraItem::ESTADO_PENDIENTE,
    ]);

    return compact(
        'moneda',
        'contabilidad',
        'proveedor',
        'cliente',
        'producto',
        'compra',
        'compraItem'
    );
}


test('registra importes obtenidos de un XML y respeta los límites del periodo', function () {
    $base = crearBaseComprobanteFase6();
    config(['app.company_ruc' => '20600000001']);
    \Illuminate\Support\Facades\Storage::fake('local');
    Sanctum::actingAs($base['contabilidad']);
    $file = \Illuminate\Http\UploadedFile::fake()->createWithContent(
        'factura.xml',
        xmlFacturaSunatFase9('20123456789', '20600000001', $base['moneda']->codigo),
    );
    $preview = $this->post('/api/contabilidad/comprobantes/preview-xml', ['xml' => $file], ['Accept' => 'application/json'])
        ->assertOk()->json();
    $datos = \Illuminate\Support\Arr::only($preview, [
        'tipo_comprobante', 'serie', 'numero', 'fecha_emision', 'emisor_ruc', 'emisor_nombre',
        'receptor_ruc', 'receptor_nombre', 'subtotal', 'igv', 'total', 'moneda_id', 'xml_hash', 'xml_path', 'items',
    ]);
    $this->postJson('/api/contabilidad/comprobantes', [
        ...$datos, 'tipo_operacion' => 'compra', 'compra_id' => $base['compra']->id, 'proveedor_id' => $base['proveedor']->id,
    ])->assertCreated()->assertJsonPath('subtotal', '100.00')->assertJsonPath('igv', '18.00')->assertJsonPath('total', '118.00');

    $compra = Comprobante::query()->where('numero', $datos['numero'])->firstOrFail();
    $usd = Moneda::create(['codigo' => 'USD', 'simbolo' => '$']);
    foreach (['2026-07-31', '2026-08-01', '2026-08-31', '2026-09-01'] as $fecha) {
        $fila = $compra->replicate();
        $fila->numero = str_replace('-', '', $fecha);
        $fila->xml_hash = null;
        $fila->fecha_emision = $fecha;
        $fila->moneda_id = $fecha === '2026-08-31' ? $usd->id : $compra->moneda_id;
        $fila->save();
    }
    $base['contabilidad']->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('contabilidad', 'web'));
    $json = $this->getJson('/api/contabilidad/estimacion-sunat?anio=2026&mes=8&tipo_cambio=3.30')
        ->assertOk()->assertJsonCount(3, 'grupos.compra')
        ->assertJsonPath('grupos.compra.0.fecha', '2026-08-01')
        ->assertJsonPath('grupos.compra.2.fecha', '2026-08-31')->json();
    if ($ruta = getenv('ERP_REPORTE_PRUEBA_JSON')) {
        file_put_contents($ruta, json_encode($json, JSON_THROW_ON_ERROR));
    }
});

test('SUNAT congela el cierre de la carga y el total convertido por factura', function () {
    $base = crearBaseComprobanteFase6();
    $usd = Moneda::firstOrCreate(['codigo' => 'USD'], ['simbolo' => '$']);
    $api = app(\App\Services\EstimacionSunatService::class);
    $http = \Illuminate\Support\Facades\Http::class;
    $http::preventStrayRequests();
    $http::fake(['https://estadisticas.bcrp.gob.pe/*' => $http::response([
        'config' => ['series' => array_map(fn ($lado) => [
            'name' => 'Tipo de cambio - TC Sistema bancario SBS (S/ por US$) - '.$lado, 'dec' => '3',
        ], ['Compra', 'Venta'])],
        'periods' => [
            ['name' => '27.Nov.26', 'values' => ['3.455', '3.465']],
            ['name' => '26.Nov.26', 'values' => ['3.462', '3.473']],
        ],
    ])]);
    \Carbon\CarbonImmutable::setTestNow('2026-11-30 12:00:00');
    try {
        Sanctum::actingAs($base['contabilidad']);
        $datos = ['tipo_operacion' => 'gasto', 'categoria_gasto' => 'servicios',
            'tipo_comprobante' => '01', 'serie' => 'F935', 'numero' => '7',
            'fecha_emision' => '2026-11-10', 'vencimiento_pendiente' => true,
            'moneda_id' => $usd->id, 'subtotal' => 100, 'igv' => 18, 'total' => 118];
        $doc = $this->postJson('/api/contabilidad/comprobantes/manual', $datos)
            ->assertCreated()->assertJsonPath('conversion_pen.fecha_registro', '2026-11-30')
            ->assertJsonPath('conversion_pen.fecha', '2026-11-27')
            ->assertJsonPath('conversion_pen.venta', '3.465')
            ->assertJsonPath('conversion_pen.total_pen', '408.87')->json();
        $this->postJson('/api/contabilidad/comprobantes/manual', ['numero' => '8', 'tc_manual' => '3.500'] + $datos)
            ->assertCreated()->assertJsonPath('conversion_pen.total_pen', '413.00');
        \Carbon\CarbonImmutable::setTestNow('2026-12-15 12:00:00');
        $reporte = $api->calcular(2026, 11, '9.0');
        expect($reporte['totales']['gasto'])->toEqual(821.87)
            ->and($reporte['historicos'])->toBe(0)
            ->and($reporte['resultado'])->toEqual(-125.37)
            ->and(Comprobante::find($doc['id'])->total)->toBe('118.00');
        $http::assertSentCount(1);
    } finally {
        \Carbon\CarbonImmutable::setTestNow();
    }
});

test('SUNAT permite continuar manualmente si falla el servicio de cambio', function () {
    $base = crearBaseComprobanteFase6();
    $usd = Moneda::firstOrCreate(['codigo' => 'USD'], ['simbolo' => '$']);
    $reporte = app(\App\Services\EstimacionSunatService::class);
    \Illuminate\Support\Facades\Http::preventStrayRequests();
    \Illuminate\Support\Facades\Http::fake(['https://estadisticas.bcrp.gob.pe/*' => \Illuminate\Support\Facades\Http::response('sin servicio', 503)]);
    expect(fn () => app(\App\Services\TipoCambioBcrp::class)->alRegistrar(['moneda_id' => $usd->id, 'total' => 10]))
        ->toThrow(\Illuminate\Validation\ValidationException::class);
    $doc = Comprobante::create(['tipo_operacion' => 'gasto', 'tipo_comprobante' => 'factura',
        'serie' => 'F901', 'numero' => '800', 'total' => '10.00', 'fecha_emision' => '2024-02-29',
        'moneda_id' => $usd->id, 'estado' => Comprobante::ESTADO_REGISTRADO]);
    expect(fn () => $reporte->calcular(2024, 2))->toThrow(\Illuminate\Validation\ValidationException::class);
    $manual = $reporte->calcular(2024, 2, '3.465');
    expect($manual['grupos']['gasto'][0]['tc']['fuente'])->toBe('Manual histórico')
        ->and($manual['resultado'])->toEqual(-5.29)
        ->and($doc->fresh()->total)->toBe('10.00');
    \Illuminate\Support\Facades\Http::assertSentCount(1);
});
