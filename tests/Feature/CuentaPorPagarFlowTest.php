<?php

use App\Models\Cliente;
use App\Models\Compra;
use App\Models\CompraItem;
use App\Models\Comprobante;
use App\Models\CuentaPorPagar;
use App\Models\Moneda;
use App\Models\Pago;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\TipoCliente;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

test('genera cuenta por pagar desde comprobante de compra de forma idempotente', function () {
    $base = crearBaseCuentaPorPagarFase7();

    Sanctum::actingAs($base['contabilidad']);

    $response = $this->postJson("/api/contabilidad/comprobantes/{$base['comprobanteCompra']->id}/cuenta-por-pagar", [
        'fecha_vencimiento' => now()->addMonth()->toDateString(),
    ])
        ->assertCreated()
        ->assertJsonPath('estado', CuentaPorPagar::ESTADO_PENDIENTE)
        ->assertJsonPath('total', '118.00')
        ->assertJsonPath('saldo', '118.00');

    $this->postJson("/api/contabilidad/comprobantes/{$base['comprobanteCompra']->id}/cuenta-por-pagar", [
        'fecha_vencimiento' => now()->addMonth()->toDateString(),
    ])
        ->assertCreated()
        ->assertJsonPath('id', $response->json('id'));

    expect(CuentaPorPagar::query()->count())->toBe(1);
});

test('no genera cuenta por pagar desde comprobante de venta', function () {
    $base = crearBaseCuentaPorPagarFase7();

    Sanctum::actingAs($base['contabilidad']);

    $this->postJson("/api/contabilidad/comprobantes/{$base['comprobanteVenta']->id}/cuenta-por-pagar")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('comprobante_id');
});

test('permite pagos parciales y bloquea sobrepago', function () {
    $base = crearBaseCuentaPorPagarFase7();

    Sanctum::actingAs($base['contabilidad']);

    $cuentaId = $this->postJson("/api/contabilidad/comprobantes/{$base['comprobanteCompra']->id}/cuenta-por-pagar")
        ->assertCreated()
        ->json('id');

    $this->postJson("/api/contabilidad/cuentas-por-pagar/{$cuentaId}/pagos", [
        'monto' => 50,
        'referencia' => 'OP-001',
        'idempotency_key' => 'pago-cxp-1',
    ])
        ->assertCreated()
        ->assertJsonPath('estado', CuentaPorPagar::ESTADO_PARCIAL)
        ->assertJsonPath('monto_pagado', '50.00')
        ->assertJsonPath('saldo', '68.00');

    $this->postJson("/api/contabilidad/cuentas-por-pagar/{$cuentaId}/pagos", [
        'monto' => 69,
        'referencia' => 'OP-002',
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('monto');

    $this->postJson("/api/contabilidad/cuentas-por-pagar/{$cuentaId}/pagos", [
        'monto' => 68,
        'referencia' => 'OP-003',
    ])
        ->assertCreated()
        ->assertJsonPath('estado', CuentaPorPagar::ESTADO_PAGADA)
        ->assertJsonPath('saldo', '0.00');
});

test('pago con misma idempotency key no duplica saldo', function () {
    $base = crearBaseCuentaPorPagarFase7();

    Sanctum::actingAs($base['contabilidad']);

    $cuentaId = $this->postJson("/api/contabilidad/comprobantes/{$base['comprobanteCompra']->id}/cuenta-por-pagar")
        ->assertCreated()
        ->json('id');

    $payload = [
        'monto' => 40,
        'idempotency_key' => 'pago-reintento-1',
    ];

    $this->postJson("/api/contabilidad/cuentas-por-pagar/{$cuentaId}/pagos", $payload)
        ->assertCreated()
        ->assertJsonPath('monto_pagado', '40.00');

    $this->postJson("/api/contabilidad/cuentas-por-pagar/{$cuentaId}/pagos", $payload)
        ->assertCreated()
        ->assertJsonPath('monto_pagado', '40.00');

    expect(Pago::query()->count())->toBe(1);
});

test('anular pago recalcula saldo', function () {
    $base = crearBaseCuentaPorPagarFase7();

    Sanctum::actingAs($base['contabilidad']);

    $cuentaId = $this->postJson("/api/contabilidad/comprobantes/{$base['comprobanteCompra']->id}/cuenta-por-pagar")
        ->assertCreated()
        ->json('id');

    $this->postJson("/api/contabilidad/cuentas-por-pagar/{$cuentaId}/pagos", [
        'monto' => 118,
    ])->assertCreated();

    $pagoId = Pago::query()->firstOrFail()->id;

    $this->patchJson("/api/contabilidad/pagos/{$pagoId}/anular")
        ->assertOk()
        ->assertJsonPath('estado', CuentaPorPagar::ESTADO_PENDIENTE)
        ->assertJsonPath('saldo', '118.00');
});

test('ventas no puede acceder a cuentas por pagar', function () {
    crearBaseCuentaPorPagarFase7();

    $ventas = User::factory()->create();
    $ventas->assignRole('ventas');

    Sanctum::actingAs($ventas);

    $this->getJson('/api/contabilidad/cuentas-por-pagar')
        ->assertForbidden();
});

test('distribuye pagos en cuotas explícitas sin modificar movimientos anteriores', function () {
    $base = crearBaseCuentaPorPagarFase7();
    Sanctum::actingAs($base['contabilidad']);
    $comprobante = $base['comprobanteCompra'];
    $id = $this->postJson("/api/contabilidad/comprobantes/{$comprobante->id}/cuenta-por-pagar")->assertCreated()->json('id');
    $ruta = "/api/contabilidad/cuentas-por-pagar/{$id}";
    $this->postJson("{$ruta}/pagos", ['monto' => 18])->assertCreated();
    $this->postJson("{$ruta}/cuotas", ['cuotas' => [
        ['importe' => 50, 'vencimiento' => '2027-01-10'],
        ['importe' => 50, 'vencimiento' => '2027-02-10'],
    ]])->assertCreated()->assertJsonPath('0.saldo', 50);

    $movimiento = ['monto' => 30, 'idempotency_key' => 'abono-cuotas', 'asignaciones_cuotas' => [
        ['cuota' => 1, 'monto' => 25], ['cuota' => 2, 'monto' => 5],
    ]];
    $this->postJson("{$ruta}/pagos", $movimiento)->assertCreated();
    $this->postJson("{$ruta}/pagos", $movimiento)->assertCreated();
    $this->postJson("{$ruta}/pagos", [
        'monto' => 26, 'asignaciones_cuotas' => [['cuota' => 1, 'monto' => 26]],
    ])->assertUnprocessable();
    $this->postJson("{$ruta}/pagos", [
        'monto' => 25, 'asignaciones_cuotas' => [['cuota' => 1, 'monto' => 25]],
    ])->assertCreated()->assertJsonPath('saldo', '45.00');
    $this->getJson("{$ruta}/cuotas")->assertOk()->assertJsonPath('0.estado', 'liquidada')
        ->assertJsonPath('0.abonado', 50)->assertJsonCount(2, '0.movimientos')
        ->assertJsonPath('1.saldo', 45);
    $this->assertDatabaseCount('pagos', 3);
    $this->assertDatabaseHas('pagos', ['asignaciones_cuotas' => null, 'monto' => 18]);
});

function crearBaseCuentaPorPagarFase7(): array
{
    test()->seed(RoleSeeder::class);

    $moneda = Moneda::create([
        'codigo' => 'PEN',
        'simbolo' => 'S/',
    ]);

    $contabilidad = User::factory()->create();
    $contabilidad->assignRole('contabilidad');
    $contabilidad->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('contabilidad.cxp', 'web'));

    $proveedor = Proveedor::create([
        'nombre' => 'Proveedor CxP',
        'ruc' => '20111111111',
        'activo' => true,
    ]);

    $tipoCliente = TipoCliente::create([
        'nombre' => 'Activo',
    ]);

    $cliente = Cliente::create([
        'nombre' => 'Cliente CxP',
        'ruc' => '20999999991',
        'estado' => 'activo',
        'tipo_cliente_id' => $tipoCliente->id,
        'moneda_id' => $moneda->id,
    ]);

    $producto = Producto::create([
        'nombre' => 'Laptop CxP',
        'sku' => 'CXP-001',
        'codigo' => 'CXP-001',
        'tipo_producto' => 'stock',
        'controla_stock' => true,
        'stock_actual' => 0,
        'stock_reservado' => 0,
        'stock_disponible' => 0,
        'stock' => 0,
        'activo' => true,
        'costo_unitario' => 100,
        'costo_promedio' => 100,
        'valor_stock' => 0,
        'moneda_id' => $moneda->id,
    ]);

    $compra = Compra::create([
        'numero' => 'CMP-CXP-001',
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

    $comprobanteCompra = Comprobante::create([
        'tipo_operacion' => Comprobante::TIPO_OPERACION_COMPRA,
        'compra_id' => $compra->id,
        'proveedor_id' => $proveedor->id,
        'emisor_ruc' => $proveedor->ruc,
        'tipo_comprobante' => 'factura',
        'serie' => 'F001',
        'numero' => '700',
        'fecha_emision' => '2026-08-13',
        'fecha_vencimiento' => now()->addMonth()->toDateString(),
        'moneda_id' => $moneda->id,
        'subtotal' => 100,
        'igv' => 18,
        'total' => 118,
        'estado' => Comprobante::ESTADO_REGISTRADO,
        'creado_por' => $contabilidad->id,
    ]);

    $comprobanteCompra->items()->create([
        'compra_item_id' => $compraItem->id,
        'producto_id' => $producto->id,
        'descripcion' => $producto->nombre,
        'cantidad' => 1,
        'valor_unitario' => 100,
        'subtotal' => 100,
        'igv' => 18,
        'total' => 118,
    ]);

    $comprobanteVenta = Comprobante::create([
        'tipo_operacion' => Comprobante::TIPO_OPERACION_VENTA,
        'cliente_id' => $cliente->id,
        'emisor_ruc' => '20600000001',
        'receptor_ruc' => $cliente->ruc,
        'tipo_comprobante' => 'factura',
        'serie' => 'F002',
        'numero' => '800',
        'moneda_id' => $moneda->id,
        'total' => 118,
        'estado' => Comprobante::ESTADO_REGISTRADO,
        'creado_por' => $contabilidad->id,
    ]);

    return compact(
        'moneda',
        'contabilidad',
        'proveedor',
        'cliente',
        'producto',
        'compra',
        'compraItem',
        'comprobanteCompra',
        'comprobanteVenta'
    );
}

test('protege la descarga y permite reemplazar una constancia de pago', function () {
    $base = crearBaseCuentaPorPagarFase7();
    $disk = \Illuminate\Support\Facades\Storage::fake('local');
    Sanctum::actingAs($base['contabilidad']);
    $comprobante = $base['comprobanteCompra'];
    $id = $this->postJson("/api/contabilidad/comprobantes/{$comprobante->id}/cuenta-por-pagar")->assertCreated()->json('id');
    $this->postJson("/api/contabilidad/cuentas-por-pagar/{$id}/pagos", ['monto' => 18])->assertCreated();
    $pago = \App\Models\Pago::query()->firstOrFail();
    $url = "/api/contabilidad/pagos/{$pago->id}/constancia";
    $this->get($url)->assertNotFound();
    foreach (['original.pdf', 'reemplazo.pdf'] as $archivo) {
        $this->post($url, ['constancia' => \Illuminate\Http\UploadedFile::fake()->create($archivo, 10, 'application/pdf')])
            ->assertNoContent();
        $ruta = $pago->fresh()->constancia_path;
        $disk->assertExists($ruta);
        expect($ruta)->not->toBe($anterior ?? null);
        $anterior = $ruta;
        $this->get($url.'?descargar=1')->assertOk()->assertDownload(basename($ruta));
    }

    $ventas = User::factory()->create();
    $ventas->assignRole('ventas');
    Sanctum::actingAs($ventas);
    $this->getJson($url)->assertForbidden();
    $this->postJson($url, [])->assertForbidden();
});

test('crea obligaciones separadas para dos facturas parciales sin duplicarlas', function () {
    $base = crearBaseCuentaPorPagarFase7();
    $primera = $base['comprobanteCompra'];
    $segunda = $primera->replicate();
    $segunda->numero = 'PARCIAL-02';
    $segunda->total = 40;
    $segunda->save();
    $service = app(\App\Services\CuentaPorPagarService::class);
    $provision = $service->crearDesdeCompra($primera->compra);
    $service->vincularComprobanteProvisional($primera);
    $cuentaPrimera = $service->crearDesdeComprobante($primera);
    $cuentaSegunda = $service->crearDesdeComprobante($segunda);
    expect($cuentaPrimera->id)->toBe($provision->id)
        ->and($cuentaSegunda->id)->not->toBe($cuentaPrimera->id)
        ->and($service->crearDesdeComprobante($segunda)->id)->toBe($cuentaSegunda->id)
        ->and((float) $cuentaSegunda->saldo)->toBe(40.0);
    $this->assertDatabaseCount('cuentas_por_pagar', 2);
    $this->assertDatabaseCount('inventario_movimientos', 0);
});

test('cheques entrega un solo mensaje con dos destinatarios y una copia sin duplicar', function () {
    config([
        'mail.default' => 'array', 'contabilidad.enviar_correos' => false,
        'contabilidad.cheques_enviar_correos' => true, 'contabilidad.cheques_dias' => '7,0',
        'contabilidad.cheques_destinatarios' => 'administracion@example.test, contabilidad@example.test',
        'contabilidad.cheques_cc' => 'luis@example.test, LUIS@example.test,contabilidad@example.test',
    ]);
    $transporte = \Illuminate\Support\Facades\Mail::mailer('array')->getSymfonyTransport();
    expect($transporte)->toBeInstanceOf(\Illuminate\Mail\Transport\ArrayTransport::class);
    $base = crearBaseCuentaPorPagarFase7();
    $comprobante = $base['comprobanteCompra'];
    $banco = \App\Models\Banco::create(['nombre' => 'Banco prueba', 'activo' => true]);
    $cheque = \App\Models\Cheque::create([
        'banco_id' => $banco->id, 'numero' => '101', 'proveedor_id' => $comprobante->proveedor_id,
        'moneda_id' => $comprobante->moneda_id, 'monto' => 50,
        'fecha_emision' => '2026-11-01', 'fecha_cheque' => '2026-11-12', 'estado' => 'registrado',
    ]);
    $cuenta = app(\App\Services\CuentaPorPagarService::class)->crearDesdeComprobante($comprobante);
    $cheque->cuentasPorPagar()->attach($cuenta->id, ['compra_id' => $comprobante->compra_id, 'monto_aplicado' => 50]);
    $opciones = ['--today' => '2026-11-05'];
    $this->artisan('cheques:enviar-alertas', $opciones + ['--dry-run' => true])
        ->expectsOutputToContain('Para: administracion@example.test, contabilidad@example.test')
        ->expectsOutputToContain('CC: luis@example.test')->assertSuccessful();
    expect($transporte->messages())->toHaveCount(0);
    $this->assertDatabaseCount((new \App\Models\ChequeAlertaEnviada)->getTable(), 0);
    $this->artisan('cheques:enviar-alertas', $opciones)->assertSuccessful();
    $this->artisan('cheques:enviar-alertas', $opciones)->assertSuccessful();
    $correo = $transporte->messages()->sole()->getOriginalMessage();
    expect(array_map(fn ($email) => $email->getAddress(), $correo->getTo()))->toBe(['administracion@example.test', 'contabilidad@example.test']);
    expect($correo->getCc())->toHaveCount(1);
    expect($correo->getCc()[0]->getAddress())->toBe('luis@example.test');
    $alerta = \App\Models\ChequeAlertaEnviada::where('cheque_id', $cheque->id)->sole();
    $historial = $alerta->historial_correo;
    expect(array_column($historial, 'estado'))->toBe(['enviado', 'enviado', 'enviado']);
    $historial[1]['estado'] = 'fallido_confirmado';
    $alerta->update(['historial_correo' => $historial]);
    $transporte->flush();
    $this->artisan('cheques:enviar-alertas', ['--today' => '2026-11-06'])->assertSuccessful();
    $reintento = $transporte->messages()->sole()->getOriginalMessage();
    expect($reintento->getTo())->toHaveCount(1);
    expect($reintento->getTo()[0]->getAddress())->toBe('contabilidad@example.test');
    expect($reintento->getCc())->toBeEmpty();
    config(['contabilidad.cheques_enviar_correos' => false, 'contabilidad.enviar_correos' => true]);
    $this->artisan('cheques:enviar-alertas', ['--today' => '2026-11-12'])->assertSuccessful();
    expect($transporte->messages())->toHaveCount(1);
});

test('recupera un intento de cheque interrumpido sin reenvío automático', function () {
    $base = crearBaseCuentaPorPagarFase7();
    \Illuminate\Support\Facades\Mail::shouldReceive('raw')->once()->andReturn(\Mockery::mock(\Illuminate\Mail\SentMessage::class));
    config(['contabilidad.cheques_enviar_correos' => false, 'contabilidad.cheques_dias' => '0', 'contabilidad.cheques_cc' => '']);
    $comprobante = $base['comprobanteCompra'];
    $banco = \App\Models\Banco::create(['nombre' => 'Banco prueba', 'activo' => true]);
    $cheque = \App\Models\Cheque::create([
        'banco_id' => $banco->id, 'numero' => '100', 'proveedor_id' => $comprobante->proveedor_id,
        'moneda_id' => $comprobante->moneda_id, 'monto' => 50,
        'fecha_emision' => '2026-11-01', 'fecha_cheque' => '2026-11-05', 'estado' => 'registrado',
    ]);
    $correo = 'contabilidad@example.test';
    $alerta = \App\Models\ChequeAlertaEnviada::create([
        'cheque_id' => $cheque->id, 'fecha_vencimiento' => '2026-11-05', 'dias_antes' => 3,
        'sent_at' => now(), 'historial_correo' => [
            ['destinatario' => $correo, 'estado' => 'procesando', 'intentos' => 1, 'fecha' => now()->subHours(2)->toIso8601String()],
        ],
    ]);
    $this->artisan('cheques:enviar-alertas', ['--today' => '2026-11-04', '--dry-run' => true])->assertSuccessful();
    expect($alerta->fresh()->historial_correo[0]['estado'])->toBe('procesando');
    $this->artisan('cheques:enviar-alertas', ['--today' => '2026-11-04'])->assertSuccessful();
    expect($alerta->fresh()->historial_correo[0]['estado'])->toBe('incierto');
    $this->artisan('cheques:conciliar-correo', [
        'alerta' => $alerta->id, 'destinatario' => $correo, 'resultado' => 'fallido_confirmado',
        'motivo' => 'Verificado en el registro del proveedor de correo.',
    ])->assertSuccessful();
    expect($alerta->fresh()->historial_correo[0]['estado'])->toBe('fallido_confirmado')
        ->and($alerta->fresh()->historial_correo[0]['intentos'])->toBe(1);

    $cuenta = app(\App\Services\CuentaPorPagarService::class)->crearDesdeComprobante($comprobante);
    $cheque->cuentasPorPagar()->attach($cuenta->id, [
        'compra_id' => $comprobante->compra_id, 'monto_aplicado' => 50,
    ]);
    config(['contabilidad.cheques_enviar_correos' => true, 'contabilidad.cheques_destinatarios' => $correo]);
    $this->artisan('cheques:enviar-alertas', ['--today' => '2026-11-04'])->assertSuccessful();
    $this->artisan('cheques:enviar-alertas', ['--today' => '2026-11-04'])->assertSuccessful();
    expect($alerta->fresh()->historial_correo[0]['estado'])->toBe('enviado')
        ->and($alerta->fresh()->historial_correo[0]['intentos'])->toBe(2);
});

test('conserva provisiones con abono o cheque al facturar', function (string $tipo) {
    $base = crearBaseCuentaPorPagarFase7();
    $factura = $base['comprobanteCompra'];
    $service = app(\App\Services\CuentaPorPagarService::class);
    $factura->compra->update(['total_estimado' => 100]);
    $provision = $service->crearDesdeCompra($factura->compra);
    if ($tipo === 'abono') {
        $service->registrarPago($provision, ['monto' => 10]);
    } else {
        $banco = \App\Models\Banco::create(['nombre' => 'Banco provisión', 'activo' => true]);
        $cheque = \App\Models\Cheque::create([
            'banco_id' => $banco->id, 'numero' => '101', 'proveedor_id' => $provision->proveedor_id,
            'moneda_id' => $provision->moneda_id, 'monto' => 10,
            'fecha_emision' => '2026-11-01', 'fecha_cheque' => '2026-11-05', 'estado' => 'registrado',
        ]);
        $cheque->cuentasPorPagar()->attach($provision->id, [
            'compra_id' => $provision->compra_id, 'monto_aplicado' => 10,
        ]);
    }

    $service->vincularComprobanteProvisional($factura);
    expect(fn () => $service->crearDesdeComprobante($factura))->toThrow(\Illuminate\Validation\ValidationException::class);
    expect($provision->fresh()->comprobante_id)->toBeNull()
        ->and($provision->pagos()->count())->toBe($tipo === 'abono' ? 1 : 0)
        ->and($provision->cheques()->count())->toBe($tipo === 'cheque' ? 1 : 0);
    $this->assertDatabaseCount('cuentas_por_pagar', 1);
    $this->assertDatabaseCount('inventario_movimientos', 0);
})->with(['abono', 'cheque']);


test('guarda una constancia privada por pago de empresa o tercero', function (string $metodo) {
    \Illuminate\Support\Facades\Storage::fake('local');
    \Illuminate\Support\Facades\Notification::fake();
    $base = crearBaseCuentaPorPagarFase7();
    Sanctum::actingAs($base['contabilidad']);
    $id = $this->postJson("/api/contabilidad/comprobantes/{$base['comprobanteCompra']->id}/cuenta-por-pagar")->assertCreated()->json('id');
    $ruta = "/api/contabilidad/cuentas-por-pagar/{$id}/pagos";
    $datos = ['monto' => '10.00', 'metodo_pago' => $metodo, 'idempotency_key' => 'pago-archivo-'.$metodo];
    if ($metodo !== 'transferencia') {
        $datos += ['pagado_por' => 'Persona de prueba', 'monto_desembolsado' => '11.00', 'numero_cuotas' => 1];
    }
    $headers = ['Accept' => 'application/json'];
    $this->post($ruta, $datos + ['constancia' => \Illuminate\Http\UploadedFile::fake()->create('error.txt', 2, 'text/plain')], $headers)->assertUnprocessable();
    $this->assertDatabaseMissing('pagos', ['cuenta_por_pagar_id' => $id]);
    foreach ([1, 2] as $intento) {
        $archivo = $metodo === 'transferencia' ? 'recibo.pdf' : 'captura.png';
        $this->post($ruta, $datos + ['constancia' => \Illuminate\Http\UploadedFile::fake()->create($archivo, 10)], $headers)->assertCreated();
    }
    $pago = \App\Models\Pago::where('cuenta_por_pagar_id', $id)->sole();
    $disco = \Illuminate\Support\Facades\Storage::disk('local');
    $disco->assertExists($pago->constancia_path);
    expect($disco->allFiles('constancias-financieras'))->toHaveCount(1);
    $this->getJson("/api/contabilidad/pagos/{$pago->id}/constancia")->assertOk();
    $ventas = User::factory()->create();
    $ventas->assignRole('ventas');
    Sanctum::actingAs($ventas);
    $this->getJson("/api/contabilidad/pagos/{$pago->id}/constancia")->assertForbidden();
})->with(['transferencia', 'efectivo_dev', 'tarjeta_dev']);
