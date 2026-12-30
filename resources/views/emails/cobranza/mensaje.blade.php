@php
$confirmado = $tipo === 'agradecimiento';
$azul = $confirmado ? '#173F78' : '#123C78';
$acento = $confirmado ? '#1674C8' : '#1D5BAA';
$logo = public_path('img/logoWILLATEC-black.png');
$imagen = isset($message) ? $message->embed($logo) : 'data:image/png;base64,'.base64_encode(file_get_contents($logo));
$importe = fn ($valor) => number_format((float) $valor, 2, '.', ',');
$simbolo = fn ($codigo) => match ($codigo) { 'PEN' => 'S/', 'USD' => 'US$', default => $codigo };
@endphp
<!doctype html>
<html lang="es">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $confirmado ? 'Confirmación de pago' : 'Aviso de cobranza' }} · {{ $numero }}</title>
    <style>
        body,
        td,
        th {
            font-family: Arial, sans-serif
        }

        .detalle td,
        .detalle th {
            border: 1px solid #d7e1ee;
            padding: 10px 6px;
            font-size: 12px;
            overflow-wrap: anywhere
        }

        .detalle th {
            font-size: 11px;
            color: white;

            background: {
                    {
                    $acento
                }
            }

            ;
            text-transform:uppercase
        }

        @media only screen and (max-width:600px) {
            .bloque {
                display: block !important;
                width: auto !important;
                text-align: left !important
            }

            .margen {
                padding: 16px !important
            }

            .detalle td,
            .detalle th {
                font-size: 11px !important;
                padding: 7px 3px !important
            }

            .detalle {
                table-layout: fixed !important
            }
        }
    </style>
</head>

<body style="margin:0;background:#eef4fc;color:#1b2d4d">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" bgcolor="#eef4fc">
        <tr>
            <td align="center" style="padding:16px 4px">
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" bgcolor="#ffffff" style="max-width:740px;border:1px solid #d7e1ee">
                    <tr bgcolor="#C6E2FA" style="background-color:#C6E2FA">
                        <td class="margen" style="padding:22px 26px;color:#123C78">
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0">
                                <tr>
                                    <td class="bloque" style="color:#123C78">
                                        <h1 style="font-size:23px;line-height:1.2;margin:0 0 6px">{{ $confirmado ? 'CONFIRMACIÓN DE PAGO' : 'AVISO DE COBRANZA' }}</h1>
                                        <span style="color:#245585;font-size:13px;font-weight:bold;letter-spacing:1px">{{ $confirmado ? 'PAGOS RECIBIDOS Y REGISTRADOS' : ($tipo === 'mora' ? 'FACTURA VENCIDA' : ($dias === 0 ? 'VENCE HOY' : 'PRÓXIMO VENCIMIENTO')) }}</span>
                                    </td>
                                    <td class="bloque" align="right" style="padding:9px 0"><img src="{{ $imagen }}" alt="WILLATEC" width="220" height="62" style="display:block;max-width:100%;height:auto"></td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                    <tr>
                        <td class="margen" style="padding:24px 26px;font-size:15px;line-height:1.55">
                            <p style="margin:0 0 12px">{{ $cliente ? 'Estimado(a) '.$cliente : 'Estimado cliente' }}:</p>
                            @if ($confirmado)
                            @include('emails.cobranza.confirmacion')
                            @else
                            @include('emails.cobranza.aviso')
                            @endif
                            <p style="margin:22px 0 0">Atentamente,<br><strong style="color:{{ $azul }}">{{ $confirmado ? 'Área' : 'Equipo' }} de Cobranza - Willatec S.A.C.</strong></p>
                        </td>
                    </tr>
                    <tr>
                        <td align="center" bgcolor="#eef4fc" style="border-top:1px solid #c5d8ee;padding:18px;font-size:13px;line-height:1.8;color:#123c78">
                            <strong>¿Necesitas mayor información?</strong><br>
                            Escríbenos a <a style="color:#1d5baa" href="mailto:cobranza@willatec.com">cobranza@willatec.com</a> &nbsp;|&nbsp;
                            <a style="color:#1d5baa" href="https://wa.me/51992785090">WhatsApp: 992 785 090</a>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>

</html>