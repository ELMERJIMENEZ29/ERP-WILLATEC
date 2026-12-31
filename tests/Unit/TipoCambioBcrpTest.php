<?php

use App\Services\TipoCambioBcrp;


function muestraCierres(): array
{
    return ['config' => ['series' => array_map(fn ($lado) => [
        'name' => 'Tipo de cambio - TC Sistema bancario SBS (S/ por US$) - '.$lado, 'dec' => '3',
    ], ['Compra', 'Venta'])], 'periods' => [
        ['name' => '27.Nov.26', 'values' => ['3.455', '3.465']],
        ['name' => '30.Nov.26', 'values' => ['n.d.', 'n.d.']],
    ]];
}

test('BCRP valida el JSON con BOM, avisos conocidos y datos faltantes', function () {
    $api = new TipoCambioBcrp;
    $json = json_encode(muestraCierres());
    foreach (['', '<br /><font><table class="xdebug-error"><tr><td>Notice: Undefined offset: 1</td></tr></table></font>'] as $sufijo) {
        $filas = $api->leer("\xEF\xBB\xBF  ".$json.$sufijo, '2026-11-25', '2026-11-30');
        expect($filas)->toHaveCount(1)->and($filas['2026-11-27']['venta'])->toBe('3.465');
    }
    $datos = muestraCierres();
    $datos['config']['series'] = array_reverse($datos['config']['series']);
    expect(fn () => $api->leer(json_encode($datos), '2026-11-25', '2026-11-30'))->toThrow(UnexpectedValueException::class);
    foreach (['31.Nov.26', '01.Dic.26', '27.Nov.26'] as $fecha) {
        $datos = muestraCierres();
        $datos['periods'][1]['name'] = $fecha;
        expect(fn () => $api->leer(json_encode($datos), '2026-11-25', '2026-11-30'))->toThrow(UnexpectedValueException::class);
    }
    expect(fn () => $api->leer($json.'<br><script>fail</script>', '2026-11-25', '2026-11-30'))->toThrow(JsonException::class);
});
