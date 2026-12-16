<?php

use App\Services\Sunat\FacturaUblParser;

test('el total UBL conserva IGV y moneda aunque exista un anticipo', function () {
    $xml = <<<'XML'
    <Invoice xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2"
             xmlns:cac="urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2">
      <cbc:ID>F001-1</cbc:ID>
      <cbc:DocumentCurrencyCode>PEN</cbc:DocumentCurrencyCode>
      <cac:TaxTotal><cbc:TaxAmount>18.00</cbc:TaxAmount></cac:TaxTotal>
      <cac:LegalMonetaryTotal>
        <cbc:LineExtensionAmount>100.00</cbc:LineExtensionAmount>
        <cbc:TaxInclusiveAmount>118.00</cbc:TaxInclusiveAmount>
        <cbc:PrepaidAmount>20.00</cbc:PrepaidAmount>
        <cbc:PayableAmount>98.00</cbc:PayableAmount>
      </cac:LegalMonetaryTotal>
    </Invoice>
    XML;

    $resultado = (new FacturaUblParser)->parse($xml);
    expect($resultado['subtotal'])->toBe(100.0)
        ->and($resultado['igv'])->toBe(18.0)
        ->and($resultado['total'])->toBe(118.0)
        ->and($resultado['moneda_codigo'])->toBe('PEN');
});
