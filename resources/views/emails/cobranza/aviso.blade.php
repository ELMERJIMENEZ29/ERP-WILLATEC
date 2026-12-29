@if ($tipo === 'mora')
<p>La factura <strong>{{ $numero }}</strong> presenta {{ abs($dias) }} {{ $dias === -1 ? 'día' : 'días' }} de vencimiento. Agradecemos confirmar la fecha de compromiso de pago para su seguimiento correspondiente.</p>
@else
<p>Le recordamos que la factura <strong>{{ $numero }}</strong> {{ $dias === 0 ? 'vence hoy' : 'vence en '.$dias.($dias === 1 ? ' día' : ' días') }}. Agradecemos nos confirme la fecha de compromiso de pago.</p>
@endif
@if ($tipo === 'mora')
<h2 style="font-size:14px;color:#123c78;margin:22px 0 10px">DETALLE DE LA FACTURA VENCIDA</h2>
@else
<h2 style="font-size:14px;color:#123c78;margin:22px 0 10px">DETALLE DE LA FACTURA PENDIENTE</h2>
@endif
<table class="detalle" width="100%" cellspacing="0" cellpadding="0" style="border-collapse:collapse;text-align:center">
    <tr bgcolor="#1D5BAA" style="color:white">
        <th>N.º factura</th>
        <th>Emisión</th>
        <th>Orden de compra</th>
        <th>Vencimiento</th>
    </tr>
    <tr bgcolor="#F0F5FC">
        <td>{{ $numero }}</td>
        <td>{{ $emision ?: '—' }}</td>
        <td>{{ $orden ?: '—' }}</td>
        <td>{{ $vencimiento }}</td>
    </tr>
    <tr bgcolor="#1D5BAA" style="color:white">
        <th>Importe con IGV</th>
        <th>Detracción %</th>
        <th>Detracción S/</th>
        <th>Neto pendiente</th>
    </tr>
    <tr>
        <td>{{ $simbolo($moneda) }} {{ $importe($total) }}</td>
        <td>{{ $porcentaje !== null ? rtrim(rtrim(number_format($porcentaje, 4, '.', ''), '0'), '.') . ' %' : '—' }}</td>
        <td>{{ $detraccion > 0 ? 'S/ '.$importe($detraccion) : '—' }}</td>
        <td><strong>{{ $simbolo($moneda) }} {{ $importe($saldo) }}</strong></td>
    </tr>
    <tr bgcolor="#DCE8F8" style="color:#123C78;font-weight:bold">
        <td colspan="3" align="right">TOTAL PENDIENTE</td>
        <td>{{ $simbolo($moneda) }} {{ $importe($saldo) }}</td>
    </tr>
</table>
<p style="font-size:14px"><strong>De haber cancelado,</strong> sírvase remitir el comprobante de pago a <a href="mailto:cobranza@willatec.com" style="color:#1d5baa">cobranza@willatec.com</a>, para la respectiva conciliación y actualización de su estado de cuenta.</p>
<h2 style="font-size:14px;color:#123c78;margin:22px 0 10px">DATOS BANCARIOS PARA REALIZAR EL PAGO</h2>
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" bgcolor="#F5F8FC" style="border:1px solid #d7e1ee">
    <tr>
        <td class="bloque" valign="top" style="padding:14px;font-size:13px;line-height:1.65">

    <strong style="color:#123c78">
        BCP &nbsp;|&nbsp; CUENTAS CORRIENTES
    </strong>

    <table role="presentation" width="100%" cellspacing="0" cellpadding="0"
        style="border-collapse:collapse;font-size:13px;line-height:1.65">

        <tr>
            <td width="43%" valign="top" style="padding:0 8px 0 0;white-space:nowrap">
                <strong>S/</strong> 191-2494330-0-51
            </td>

            <td width="57%" valign="top" style="padding:0;white-space:nowrap">
                CCI: 00219100249433005157
            </td>
        </tr>

        <tr>
            <td valign="top" style="padding:0 8px 0 0;white-space:nowrap">
                <strong>US$</strong> 193-2421813-1-66
            </td>

            <td valign="top" style="padding:0;white-space:nowrap">
                CCI: 00219300242181316612
            </td>
        </tr>

        <tr>
            <td valign="top" style="padding:0 8px 0 0;white-space:nowrap">
                WILLATEC S.A.C.
            </td>

            <td valign="top" style="padding:0;white-space:nowrap">
                RUC: 20602503331
            </td>
        </tr>

    </table>

</td>
        <td class="bloque" valign="middle" style="padding:14px;border-left:1px solid #d7e1ee;font-size:13px;line-height:1.7;color:#123c78">
            <strong>BANCO DE LA NACIÓN</strong><br>Cuenta de detracción<br><strong>N.º 00-012-043538</strong>
        </td>
    </tr>
</table>