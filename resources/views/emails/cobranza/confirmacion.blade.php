<p>Confirmamos la recepción y el registro del pago total de la factura <strong>{{ $numero }}</strong>. Agradecemos su puntualidad y compromiso con el cumplimiento de sus obligaciones de pago.</p>
<h2 style="font-size:14px;color:#173F78;margin:22px 0 10px">DETALLE DE PAGOS REGISTRADOS</h2>
<table class="detalle" width="100%" cellspacing="0" cellpadding="0" style="border-collapse:collapse;text-align:center">
    <tr bgcolor="#1674C8" style="color:white">
        <th>N.º de factura</th>
        <th>Fecha de pago</th>
        <th>Moneda</th>
        <th>Importe pagado</th>
        <th>N.º de operación / referencia</th>
    </tr>
    @forelse ($pagos as $pago)
    <tr bgcolor="{{ $loop->odd ? '#F4F8FD' : '#FFFFFF' }}">
        <td>{{ $numero }}</td>
        <td>{{ $pago['fecha'] ?: '—' }}</td>
        <td>{{ $simbolo($pago['moneda']) }}</td>
        <td>{{ $importe($pago['monto']) }}</td>
        <td>{{ $pago['referencia'] ?: '—' }}</td>
    </tr>
    @empty
    <tr>
        <td colspan="5">Factura cancelada en su totalidad. Sin detalle de abonos disponible.</td>
    </tr>
    @endforelse
    @foreach ($totales as $codigo => $valor)
    <tr bgcolor="#EAF2FB" style="font-weight:bold;color:#173F78">
        <td colspan="3" align="right">TOTAL DE PAGOS CONFIRMADOS</td>
        <td colspan="2">{{ $simbolo($codigo) }} {{ $importe($valor) }}</td>
    </tr>
    @endforeach
</table>
<p>Los pagos indicados han sido registrados en nuestro sistema y aplicados a la factura señalada. Si necesita alguna aclaración sobre este registro, estaremos atentos para ayudarle.</p>