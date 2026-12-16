<?php

namespace App\Console\Commands;

use App\Models\Comprobante;
use App\Services\Sunat\FacturaUblParser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class DiagnosticarImportesXml extends Command
{
    protected $signature = 'contabilidad:diagnosticar-importes-xml';

    protected $description = 'Detecta diferencias con XML históricos y muestra los saldos afectados sin modificar registros';

    public function handle(FacturaUblParser $parser): int
    {
        $disk = Storage::disk('public');
        $sinXml = 0;
        $diferencias = 0;
        Comprobante::query()->with(['cuentaPorPagar', 'cuentaPorCobrar'])->chunkById(100, function ($comprobantes) use ($disk, $parser, &$sinXml, &$diferencias): void {
            foreach ($comprobantes as $comprobante) {
                if (! $comprobante->xml_path || ! $disk->exists($comprobante->xml_path)) {
                    $sinXml++;
                    continue;
                }

                try {
                    $total = $parser->parse($disk->get($comprobante->xml_path) ?? '')['total'];
                } catch (ValidationException) {
                    $this->warn("XML inválido para comprobante #{$comprobante->id}");
                    continue;
                }

                if (round((float) $comprobante->total, 2) === $total) {
                    continue;
                }
                $diferencias++;
                $cuenta = $comprobante->cuentaPorPagar ?? $comprobante->cuentaPorCobrar;
                $pagado = $cuenta?->monto_pagado ?? $cuenta?->monto_cobrado ?? '—';
                $saldo = $cuenta?->saldo ?? '—';
                $this->line("#{$comprobante->id} {$comprobante->tipo_operacion} • registrado {$comprobante->total} • XML {$total} • aplicado {$pagado} • saldo {$saldo}");
            }
        });

        $this->info("Diferencias: {$diferencias}. Sin XML disponible: {$sinXml}.");

        return self::SUCCESS;
    }
}
