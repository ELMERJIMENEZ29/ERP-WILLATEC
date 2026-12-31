<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use JsonException;
use UnexpectedValueException;

final class TipoCambioBcrp
{
    private const API = 'https://estadisticas.bcrp.gob.pe/estadisticas/series/api/PD04639PD-PD04640PD/json/';

    private const MESES = ['ene' => 1, 'jan' => 1, 'feb' => 2, 'mar' => 3, 'abr' => 4, 'apr' => 4,
        'may' => 5, 'jun' => 6, 'jul' => 7, 'ago' => 8, 'aug' => 8, 'sep' => 9, 'set' => 9,
        'oct' => 10, 'nov' => 11, 'dic' => 12, 'dec' => 12];

    public function consultar(string $desde, string $hasta, bool $actualizar = false): array
    {
        try {
            $key = "bcrp:sbs:v1:$desde:$hasta";
            if (! $actualizar && ($previo = Cache::get($key)) !== null) {
                return $previo;
            }

            $respuesta = Http::acceptJson()->connectTimeout(4)->timeout(12)
                ->withOptions(['allow_redirects' => false, 'verify' => true])
                ->get(self::API.$desde.'/'.$hasta);
            if (! $respuesta->ok()) {
                throw new UnexpectedValueException('Estado BCRP inválido');
            }

            $cierres = $this->leer($respuesta->body(), $desde, $hasta);
            if ($cierres) {
                Cache::put($key, $cierres, 900);
            }

            return $cierres;
        } catch (ConnectionException|JsonException|UnexpectedValueException $error) {
            throw ValidationException::withMessages(['tipo_cambio' => 'No se pudo validar el tipo de cambio BCRP. Reintenta o selecciona TC manual.']);
        }
    }

    public function leer(string $texto, string $desde, string $hasta): array
    {
        $texto = trim(preg_replace('/^\xEF\xBB\xBF/', '', trim($texto)));
        try {
            $datos = json_decode($texto, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            $pos = strpos($texto, '<br');
            if ($pos === false || ! str_starts_with($texto, '{')) {
                throw $error;
            }
            $cola = substr($texto, $pos);
            if (! preg_match('~^<br\s*/?>\s*<(?:font|table|b)\b~i', $cola)
                || ! str_contains($cola, 'xdebug-error') || ! str_contains(strip_tags($cola), 'Notice:')
                || preg_match('~<(?:script|iframe|form|html|body)\b~i', $cola)) {
                throw $error;
            }
            $datos = json_decode(substr($texto, 0, $pos), true, 64, JSON_THROW_ON_ERROR);
        }
        $series = $datos['config']['series'] ?? null;
        if (! is_array($series) || ! array_is_list($series) || count($series) !== 2
            || ! is_array($datos['periods'] ?? null) || ! array_is_list($datos['periods'])) {
            throw new UnexpectedValueException('Respuesta BCRP incompleta');
        }
        foreach (['Compra', 'Venta'] as $i => $lado) {
            $nombre = $series[$i]['name'] ?? null;
            if (! is_string($nombre) || ! preg_match('~(?:TC )?sistema bancario SBS\s*\(S/\s*por\s*US\$\)\s*-\s*'.$lado.'\s*$~i', $nombre)
                || (string) ($series[$i]['dec'] ?? '') !== '3') {
                throw new UnexpectedValueException('Serie BCRP inesperada');
            }
        }
        $cierres = [];
        $vistos = [];
        foreach ($datos['periods'] as $fila) {
            $valores = $fila['values'] ?? null;
            if (! is_string($fila['name'] ?? null) || ! preg_match('/^(\d{1,2})\.([A-Za-z]{3})\.(\d{2}|\d{4})$/D', trim($fila['name']), $m)
                || ! is_array($valores) || array_keys($valores) !== [0, 1]) {
                throw new UnexpectedValueException('Periodo BCRP inesperado');
            }
            $mes = self::MESES[strtolower($m[2])] ?? 0;
            $anio = strlen($m[3]) === 4 ? (int) $m[3] : intdiv((int) substr($desde, 0, 4), 100) * 100 + (int) $m[3];
            if (strlen($m[3]) === 2 && $anio < (int) substr($desde, 0, 4)) {
                $anio += 100;
            }
            $fecha = sprintf('%04d-%02d-%02d', $anio, $mes, $m[1]);
            if (! checkdate($mes, (int) $m[1], $anio) || $fecha < $desde || $fecha > $hasta || isset($vistos[$fecha])) {
                throw new UnexpectedValueException('Fecha fuera de rango o repetida');
            }
            $vistos[$fecha] = true;
            $compra = $this->decimal($valores[0]);
            $venta = $this->decimal($valores[1]);
            if ($venta !== null) {
                $cierres[$fecha] = compact('fecha', 'compra', 'venta');
            }
        }
        krsort($cierres);

        return $cierres;
    }

    private function decimal(mixed $valor): ?string
    {
        if ($valor === null || (is_string($valor) && in_array(strtolower(trim($valor)), ['', 'n.d.', 'n.d'], true))) {
            return null;
        }
        if (! is_scalar($valor) || is_bool($valor) || ! preg_match('/^\d{1,3}(?:\.\d{1,3})?$/D', trim((string) $valor))
            || (float) $valor <= 0) {
            throw new UnexpectedValueException('Tipo de cambio no válido');
        }

        return number_format((float) $valor, 3, '.', '');
    }

    public function alRegistrar(array $data): ?array
    {
        $codigo = \App\Models\Moneda::whereKey($data['moneda_id'] ?? null)->value('codigo');
        if ($codigo !== 'USD') {
            if (isset($data['tc_manual'])) {
                throw ValidationException::withMessages(['tc_manual' => 'El tipo de cambio manual solo corresponde a facturas en USD.']);
            }
            return null;
        }
        $dia = \Carbon\CarbonImmutable::now('America/Lima');
        $manual = $data['tc_manual'] ?? null;
        if ($manual !== null) {
            $tc = ['fuente' => 'Manual', 'fecha' => null, 'compra' => null, 'venta' => (string) $manual];
        } else {
            $cierres = $this->consultar($dia->subDays(45)->toDateString(), $dia->subDay()->toDateString());
            if (! $cierres) {
                throw ValidationException::withMessages(['tc_manual' => 'No hay cierre BCRP válido. Ingresa el TC venta manual para registrar la factura.']);
            }
            $tc = ['fuente' => 'BCRP / SBS', ...reset($cierres)];
        }
        foreach (['total', 'igv', 'subtotal'] as $campo) {
            $tc[$campo.'_pen'] = (string) \Brick\Math\BigDecimal::of($data[$campo] ?? 0)
                ->toScale(2, \Brick\Math\RoundingMode::HALF_UP)->multipliedBy($tc['venta'])
                ->toScale(2, \Brick\Math\RoundingMode::HALF_UP);
        }

        return $tc + ['fecha_registro' => $dia->toDateString()];
    }
}
