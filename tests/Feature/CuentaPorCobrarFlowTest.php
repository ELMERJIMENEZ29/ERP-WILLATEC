<?php

use App\Models\Cliente;
use App\Models\Cobro;
use App\Models\Comprobante;
use App\Models\Cotizacion;
use App\Models\CuentaPorCobrar;
use App\Models\EstadoCotizacion;
use App\Models\Moneda;
use App\Models\OcRecibida;
use App\Models\Plantilla;
use App\Models\Plataforma;
use App\Models\TipoCliente;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

test('cobranza simulada registra un solo recordatorio y agradecimiento', function () {
    config(['contabilidad.enviar_correos' => true]);
    config(['mail.default' => 'array', 'mail.mailers.cobranza.transport' => 'array',
        'mail.mailers.cobranza.from.address' => 'cobranza@example.test',
        'mail.from.address' => 'licencias@example.test']);
    $licencias = \Illuminate\Support\Facades\Mail::mailer('array')->getSymfonyTransport();
    $transporte = \Illuminate\Support\Facades\Mail::mailer('cobranza')->getSymfonyTransport();
    expect($transporte)->toBeInstanceOf(\Illuminate\Mail\Transport\ArrayTransport::class);
    $moneda = Moneda::create(['codigo' => 'PEN', 'simbolo' => 'S/']);
    $comprobante = Comprobante::create([
        'tipo_operacion' => 'venta', 'tipo_comprobante' => '01', 'serie' => 'F001', 'numero' => '901',
        'fecha_emision' => now()->toDateString(), 'moneda_id' => $moneda->id, 'total' => 118,
    ]);
    $cuenta = CuentaPorCobrar::create([
        'comprobante_id' => $comprobante->id, 'moneda_id' => $moneda->id,
        'fecha_vencimiento' => now('America/Lima')->addDays(4)->toDateString(),
        'total' => 118, 'saldo' => 80, 'estado' => CuentaPorCobrar::ESTADO_PARCIAL,
        'cobranza_automatica' => true, 'correo_cobranza' => 'pruebas@example.test',
    ]);
    $servicio = app(\App\Services\ComunicacionesCobranzaService::class);
    config(['contabilidad.enviar_correos' => false, 'contabilidad.cobranza_prueba' => 'outlook@example.test']);
    $this->artisan('cobranza:probar', ['--dry-run' => true, '--cuenta' => $cuenta->id])
        ->expectsOutputToContain('outlook@example.test')->expectsOutputToContain('vencimiento | [PRUEBA]')->assertSuccessful();
    $this->artisan('cobranza:probar', ['--cuenta' => $cuenta->id, '--today' => now('America/Lima')->addDays(5)->toDateString()])
        ->expectsOutputToContain('mora | [PRUEBA]')->assertSuccessful();
    $this->artisan('cobranza:probar', ['--cuenta' => $cuenta->id, '--dry-run' => true, '--enviar' => true])->assertFailed();
    $this->artisan('cobranza:probar', ['--cuenta' => $cuenta->id, '--today' => '2026-02-30'])->assertFailed();
    $this->artisan('cobranza:probar', ['--enviar' => true])->assertFailed();
    $this->artisan('cobranza:probar', ['--cuenta' => $cuenta->id, '--tipo' => 'agradecimiento', '--enviar' => true])->assertFailed();
    $this->artisan('cobranza:previsualizar')->assertFailed();
    $this->artisan('cobranza:probar', ['--cuenta' => $cuenta->id, '--today' => now('America/Lima')->subDays(7)->toDateString()])->assertFailed();
    $this->artisan('cobranza:probar', ['--cuenta' => $cuenta->id, '--today' => $cuenta->fecha_vencimiento->toDateString()])
        ->expectsOutputToContain('vencimiento | [PRUEBA]')->assertSuccessful();
    $cuenta->update(['cobranza_automatica' => false]);
    $this->artisan('cobranza:probar', ['--cuenta' => $cuenta->id, '--enviar' => true])->assertFailed();
    $cuenta->update(['cobranza_automatica' => true]);
    $comprobante->update(['receptor_nombre' => 'Receptor de la factura']);
    $this->assertDatabaseCount('comunicaciones_cobranza', 0);
    expect($transporte->messages())->toHaveCount(0);
    $this->artisan('cobranza:probar', ['--enviar' => true, '--cuenta' => $cuenta->id, '--tipo' => 'mora',
        '--today' => now('America/Lima')->addDays(5)->toDateString()])->assertSuccessful();
    $mensaje = $transporte->messages()->sole()->getOriginalMessage();
    expect($mensaje->getHtmlBody())->toContain('F001-901', 'S/ 80.00', 'FACTURA VENCIDA', 'Receptor de la factura')->not->toContain('demostración', 'F001-00001234');
    expect($mensaje->getFrom()[0]->getAddress())->toBe('cobranza@example.test');
    expect($mensaje->getTo()[0]->getAddress())->toBe('outlook@example.test');
    $transporte->flush();
    $this->assertDatabaseCount('comunicaciones_cobranza', 0);
    config(['contabilidad.enviar_correos' => true]);
    $servicio->procesar($cuenta->id);
    $servicio->procesar($cuenta->id);
    $this->assertDatabaseCount('comunicaciones_cobranza', 1);
    $this->assertDatabaseHas('comunicaciones_cobranza', ['tipo' => 'vencimiento', 'estado' => 'enviado']);
    $html = $transporte->messages()->first()->getOriginalMessage()->getHtmlBody();
    expect($html)->toContain('PRÓXIMO VENCIMIENTO', 'F001-901', 'S/ 80.00', '191-2494330-0-51', 'cid:')
        ->not->toContain('FACTURA VENCIDA');
    $cuenta->update(['fecha_vencimiento' => now('America/Lima')->subDays(2)->toDateString()]);
    $servicio->procesar($cuenta->id);
    $servicio->procesar($cuenta->id);
    $this->assertDatabaseHas('comunicaciones_cobranza', ['tipo' => 'mora', 'estado' => 'enviado']);
    expect($transporte->messages()->last()->getOriginalMessage()->getHtmlBody())->toContain('FACTURA VENCIDA', 'hace 2 días');
    $cuenta->cobros()->create([
        'fecha_cobro' => now()->toDateString(), 'monto' => 118, 'moneda_id' => $moneda->id,
        'estado' => Cobro::ESTADO_REGISTRADO, 'referencia' => 'OP-123 <prueba>',
    ]);
    $cuenta->update(['estado' => CuentaPorCobrar::ESTADO_COBRADA, 'saldo' => 0]);
    $this->artisan('cobranza:probar', ['--cuenta' => $cuenta->id, '--tipo' => 'agradecimiento', '--dry-run' => true])
        ->expectsOutputToContain('agradecimiento | [PRUEBA]')->assertSuccessful();
    $servicio->procesar($cuenta->id, true);
    $servicio->procesar($cuenta->id, true);
    $this->assertDatabaseCount('comunicaciones_cobranza', 3);
    $this->assertDatabaseHas('comunicaciones_cobranza', ['tipo' => 'agradecimiento', 'estado' => 'enviado']);
    expect($transporte->messages())->toHaveCount(3);
    foreach ($transporte->messages() as $mensaje) {
        expect($mensaje->getOriginalMessage()->getHtmlBody())->toContain('width="164" height="46"', 'cid:');
        expect($mensaje->getOriginalMessage()->getFrom()[0]->getAddress())->toBe('cobranza@example.test');
    }
    expect($licencias->messages())->toHaveCount(0);
    expect($transporte->messages()->last()->getOriginalMessage()->getHtmlBody())
        ->toContain('CONFIRMACIÓN DE PAGO', 'OP-123 &lt;prueba&gt;', 'S/ 118.00')
        ->not->toContain('DATOS BANCARIOS');
});

test('genera cuenta por cobrar desde comprobante de venta y sincroniza oc', function () {
    $base = crearBaseCuentaPorCobrarFase8();

    Sanctum::actingAs($base['contabilidad']);

    $response = $this->postJson("/api/contabilidad/comprobantes/{$base['comprobanteVenta']->id}/cuenta-por-cobrar", [
        'fecha_vencimiento' => now()->addMonth()->toDateString(),
    ])
        ->assertCreated()
        ->assertJsonPath('estado', CuentaPorCobrar::ESTADO_PENDIENTE)
        ->assertJsonPath('total', '236.00')
        ->assertJsonPath('saldo', '236.00');

    $this->postJson("/api/contabilidad/comprobantes/{$base['comprobanteVenta']->id}/cuenta-por-cobrar", [
        'fecha_vencimiento' => now()->addMonth()->toDateString(),
    ])
        ->assertCreated()
        ->assertJsonPath('id', $response->json('id'));

    expect(CuentaPorCobrar::query()->count())->toBe(1);
    expect($base['oc']->fresh()->estado_financiero)->toBe(OcRecibida::ESTADO_FINANCIERO_PENDIENTE);
});

test('no genera cuenta por cobrar desde comprobante de compra', function () {
    $base = crearBaseCuentaPorCobrarFase8();

    Sanctum::actingAs($base['contabilidad']);

    $this->postJson("/api/contabilidad/comprobantes/{$base['comprobanteCompra']->id}/cuenta-por-cobrar")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('comprobante_id');
});

test('permite cobros parciales bloquea sobrecobro y marca oc cobrada', function () {
    $base = crearBaseCuentaPorCobrarFase8();

    Sanctum::actingAs($base['contabilidad']);

    $cuentaId = $this->postJson("/api/contabilidad/comprobantes/{$base['comprobanteVenta']->id}/cuenta-por-cobrar")
        ->assertCreated()
        ->json('id');

    $this->postJson("/api/contabilidad/cuentas-por-cobrar/{$cuentaId}/cobros", [
        'monto' => 100,
        'referencia' => 'COB-001',
        'idempotency_key' => 'cobro-cxc-1',
    ])
        ->assertCreated()
        ->assertJsonPath('estado', CuentaPorCobrar::ESTADO_PARCIAL)
        ->assertJsonPath('monto_cobrado', '100.00')
        ->assertJsonPath('saldo', '136.00');

    expect($base['oc']->fresh()->estado_financiero)->toBe('parcial');

    $this->postJson("/api/contabilidad/cuentas-por-cobrar/{$cuentaId}/cobros", [
        'monto' => 137,
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('monto');

    $this->postJson("/api/contabilidad/cuentas-por-cobrar/{$cuentaId}/cobros", [
        'monto' => 136,
    ])
        ->assertCreated()
        ->assertJsonPath('estado', CuentaPorCobrar::ESTADO_COBRADA)
        ->assertJsonPath('saldo', '0.00');

    expect($base['oc']->fresh()->estado_financiero)->toBe('cobrado');
});

test('cobro con misma idempotency key no duplica saldo', function () {
    $base = crearBaseCuentaPorCobrarFase8();

    Sanctum::actingAs($base['contabilidad']);

    $cuentaId = $this->postJson("/api/contabilidad/comprobantes/{$base['comprobanteVenta']->id}/cuenta-por-cobrar")
        ->assertCreated()
        ->json('id');

    $payload = [
        'monto' => 40,
        'idempotency_key' => 'cobro-reintento-1',
    ];

    $this->postJson("/api/contabilidad/cuentas-por-cobrar/{$cuentaId}/cobros", $payload)
        ->assertCreated()
        ->assertJsonPath('monto_cobrado', '40.00');

    $this->postJson("/api/contabilidad/cuentas-por-cobrar/{$cuentaId}/cobros", $payload)
        ->assertCreated()
        ->assertJsonPath('monto_cobrado', '40.00');

    expect(Cobro::query()->count())->toBe(1);
});

test('ventas no puede acceder a cuentas por cobrar', function () {
    crearBaseCuentaPorCobrarFase8();

    $ventas = User::factory()->create();
    $ventas->assignRole('ventas');

    Sanctum::actingAs($ventas);

    $this->getJson('/api/contabilidad/cuentas-por-cobrar')
        ->assertForbidden();
});

test('distribuye cobros en cuotas explícitas sin modificar movimientos anteriores', function () {
    $base = crearBaseCuentaPorCobrarFase8();
    Sanctum::actingAs($base['contabilidad']);
    $comprobante = $base['comprobanteVenta'];
    $id = $this->postJson("/api/contabilidad/comprobantes/{$comprobante->id}/cuenta-por-cobrar")->assertCreated()->json('id');
    $ruta = "/api/contabilidad/cuentas-por-cobrar/{$id}";
    $this->postJson("{$ruta}/cobros", ['monto' => 18])->assertCreated();
    $this->postJson("{$ruta}/cuotas", ['cuotas' => [
        ['importe' => 50, 'vencimiento' => '2027-01-10'],
        ['importe' => 168, 'vencimiento' => '2027-02-10'],
    ]])->assertCreated()->assertJsonPath('0.saldo', 50);

    $movimiento = ['monto' => 30, 'idempotency_key' => 'abono-cuotas', 'asignaciones_cuotas' => [
        ['cuota' => 1, 'monto' => 25], ['cuota' => 2, 'monto' => 5],
    ]];
    $this->postJson("{$ruta}/cobros", $movimiento)->assertCreated();
    $this->postJson("{$ruta}/cobros", $movimiento)->assertCreated();
    $this->postJson("{$ruta}/cobros", [
        'monto' => 26, 'asignaciones_cuotas' => [['cuota' => 1, 'monto' => 26]],
    ])->assertUnprocessable();
    $this->postJson("{$ruta}/cobros", [
        'monto' => 25, 'asignaciones_cuotas' => [['cuota' => 1, 'monto' => 25]],
    ])->assertCreated()->assertJsonPath('saldo', '163.00');
    $this->getJson("{$ruta}/cuotas")->assertOk()->assertJsonPath('0.estado', 'liquidada')
        ->assertJsonPath('0.abonado', 50)->assertJsonCount(2, '0.movimientos')
        ->assertJsonPath('1.saldo', 163);
    $this->assertDatabaseCount('cobros', 3);
    $this->assertDatabaseHas('cobros', ['asignaciones_cuotas' => null, 'monto' => 18]);
});

function crearBaseCuentaPorCobrarFase8(): array
{
    test()->seed(RoleSeeder::class);

    $moneda = Moneda::create([
        'codigo' => 'PEN',
        'simbolo' => 'S/',
    ]);

    $contabilidad = User::factory()->create();
    $contabilidad->assignRole('contabilidad');
    $contabilidad->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('contabilidad.cxc', 'web'));

    $ventas = User::factory()->create();
    $ventas->assignRole('ventas');

    $tipoCliente = TipoCliente::create([
        'nombre' => 'Activo',
    ]);

    $cliente = Cliente::create([
        'nombre' => 'Cliente CxC',
        'ruc' => '20888888888',
        'correo' => 'cliente-cxc@test.local',
        'estado' => 'activo',
        'tipo_cliente_id' => $tipoCliente->id,
        'moneda_id' => $moneda->id,
    ]);

    $estadoAprobada = EstadoCotizacion::create([
        'nombre' => 'aprobada',
    ]);

    $plantilla = Plantilla::create([
        'nombre' => 'WILLATEC SOLES',
        'incluye_igv' => false,
        'formato_pdf' => 'willatec-soles',
        'activo' => true,
    ]);

    $plataforma = Plataforma::create([
        'nombre' => 'correo',
    ]);

    $cotizacion = Cotizacion::create([
        'numero' => 'COT-CXC-001',
        'fecha' => '2026-08-13',
        'validez_dias' => 10,
        'forma_pago' => 'AL CONTADO',
        'tipo_cambio' => 1,
        'titulo' => 'Cotizacion CxC',
        'modo_distribucion' => 'POR_ITEM',
        'moneda_id' => $moneda->id,
        'subtotal' => 200,
        'igv' => 36,
        'total' => 236,
        'ganancia' => 20,
        'total_gasto' => 180,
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

    $oc = OcRecibida::create([
        'numero' => 'OCR-CXC-001',
        'fecha_recepcion' => '2026-08-13',
        'estado' => OcRecibida::ESTADO_ATENDIDO,
        'estado_comercial' => OcRecibida::ESTADO_COMERCIAL_CERRADA,
        'estado_logistico' => OcRecibida::ESTADO_LOGISTICO_ENTREGADO,
        'estado_documental' => OcRecibida::ESTADO_DOCUMENTAL_COMPLETO,
        'estado_financiero' => OcRecibida::ESTADO_FINANCIERO_PENDIENTE,
        'cliente_nombre' => $cliente->nombre,
        'cliente_ruc' => $cliente->ruc,
        'cliente_correo' => $cliente->correo,
        'cotizacion_id' => $cotizacion->id,
        'cliente_id' => $cliente->id,
        'user_id' => $ventas->id,
    ]);

    $comprobanteVenta = Comprobante::create([
        'tipo_operacion' => Comprobante::TIPO_OPERACION_VENTA,
        'oc_recibida_id' => $oc->id,
        'cotizacion_id' => $cotizacion->id,
        'cliente_id' => $cliente->id,
        'emisor_ruc' => '20600000001',
        'receptor_ruc' => $cliente->ruc,
        'tipo_comprobante' => 'factura',
        'serie' => 'F002',
        'numero' => '910',
        'moneda_id' => $moneda->id,
        'subtotal' => 200,
        'igv' => 36,
        'total' => 236,
        'estado' => Comprobante::ESTADO_REGISTRADO,
        'creado_por' => $contabilidad->id,
    ]);

    $comprobanteCompra = Comprobante::create([
        'tipo_operacion' => Comprobante::TIPO_OPERACION_COMPRA,
        'emisor_ruc' => '20111111111',
        'tipo_comprobante' => 'factura',
        'serie' => 'F001',
        'numero' => '901',
        'moneda_id' => $moneda->id,
        'total' => 118,
        'estado' => Comprobante::ESTADO_REGISTRADO,
        'creado_por' => $contabilidad->id,
    ]);

    return compact(
        'moneda',
        'contabilidad',
        'ventas',
        'cliente',
        'cotizacion',
        'oc',
        'comprobanteVenta',
        'comprobanteCompra'
    );
}


test('constancia de cobro se reemplaza y descarga solo con permiso', function () {
    $base = crearBaseCuentaPorCobrarFase8();
    $disk = \Illuminate\Support\Facades\Storage::fake('local');
    Sanctum::actingAs($base['contabilidad']);
    $comprobante = $base['comprobanteVenta'];
    $id = $this->postJson("/api/contabilidad/comprobantes/{$comprobante->id}/cuenta-por-cobrar")->assertCreated()->json('id');
    $this->postJson("/api/contabilidad/cuentas-por-cobrar/{$id}/cobros", ['monto' => 20])->assertCreated();
    $cobro = \App\Models\Cobro::query()->firstOrFail();
    $url = "/api/contabilidad/cobros/{$cobro->id}/constancia";
    $this->get($url)->assertNotFound();

    $previa = null;
    foreach (['original.pdf', 'reemplazo.pdf'] as $nombre) {
        $this->post($url, ['constancia' => \Illuminate\Http\UploadedFile::fake()->create($nombre, 10, 'application/pdf')])
            ->assertNoContent();
        $ruta = $cobro->fresh()->constancia_path;
        $disk->assertExists($ruta);
        expect($ruta)->not->toBe($previa);
        $this->get($url.'?descargar=1')->assertOk()->assertDownload(basename($ruta));
        $previa = $ruta;
    }

    $logistica = User::factory()->create()->assignRole('logistica');
    Sanctum::actingAs($logistica);
    $this->getJson($url)->assertForbidden();
    $this->postJson($url, [])->assertForbidden();
});


test('amplia vencimientos y registra constancia privada junto al cobro sin duplicarlo', function () {
    \Illuminate\Support\Facades\Storage::fake('local');
    \Illuminate\Support\Facades\Notification::fake();
    $base = crearBaseCuentaPorCobrarFase8();
    Sanctum::actingAs($base['contabilidad']);
    $comprobante = $base['comprobanteVenta'];
    $id = $this->postJson("/api/contabilidad/comprobantes/{$comprobante->id}/cuenta-por-cobrar")->assertCreated()->json('id');
    $ruta = "/api/contabilidad/cuentas-por-cobrar/{$id}";
    $fecha = now()->addYears(3)->toDateString();
    $datos = ['fecha_nueva' => $fecha, 'motivo' => 'Solicitud del cliente'];
    $this->postJson("$ruta/ampliar-vencimiento", $datos)->assertOk()->assertJsonPath('fecha_vencimiento', $fecha);
    $this->postJson("$ruta/ampliar-vencimiento", $datos)->assertUnprocessable();
    $this->postJson("$ruta/cuotas", ['cuotas' => [['importe' => 236, 'vencimiento' => $fecha]]])->assertCreated();
    $datos['fecha_nueva'] = now()->addYears(4)->toDateString();
    $this->postJson("$ruta/ampliar-vencimiento", $datos)->assertUnprocessable();
    $this->postJson("$ruta/ampliar-vencimiento", $datos + ['cuota' => 1])->assertOk();
    $this->getJson("$ruta/cuotas")->assertJsonPath('0.vencimiento', $datos['fecha_nueva']);
    $payload = ['monto' => 15, 'idempotency_key' => 'prueba-constancia', 'asignaciones_cuotas' => [['cuota' => 1, 'monto' => 15]]];
    $this->post("$ruta/cobros", $payload + ['constancia' => \Illuminate\Http\UploadedFile::fake()->create('mal.txt', 2, 'text/plain')], ['Accept' => 'application/json'])->assertUnprocessable();
    foreach ([1, 2] as $intento) {
        $this->post("$ruta/cobros", $payload + ['constancia' => \Illuminate\Http\UploadedFile::fake()->create('pago.pdf', 8, 'application/pdf')], ['Accept' => 'application/json'])->assertCreated();
    }
    $registro = \App\Models\Cobro::where('cuenta_por_cobrar_id', $id)->sole();
    \Illuminate\Support\Facades\Storage::disk('local')->assertExists($registro->constancia_path);
    expect(\Illuminate\Support\Facades\Storage::disk('local')->allFiles('constancias-financieras'))->toHaveCount(1);
    $this->getJson("/api/contabilidad/cobros/{$registro->id}/constancia")->assertOk();
    Sanctum::actingAs($base['ventas']);
    $this->postJson("$ruta/ampliar-vencimiento", $datos)->assertForbidden();
});
