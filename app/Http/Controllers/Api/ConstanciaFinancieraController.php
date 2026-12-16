<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Cobro;
use App\Models\Pago;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class ConstanciaFinancieraController extends Controller
{
    public function handle(Request $request, int $movimiento)
    {
        $model = $request->routeIs('constancias.pagos') ? Pago::class : Cobro::class;
        $registro = $model::query()->findOrFail($movimiento);
        $disk = Storage::disk('local');

        if (! $request->isMethod('POST')) {
            abort_unless($registro->constancia_path && $disk->exists($registro->constancia_path), 404);

            return $request->boolean('descargar')
                ? $disk->download($registro->constancia_path)
                : $disk->response($registro->constancia_path);
        }

        $request->validate(['constancia' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240']]);
        DB::transaction(function () use ($request, $model, $movimiento): void {
            $registro = $model::query()->lockForUpdate()->findOrFail($movimiento);
            $anterior = $registro->constancia_path;
            $ruta = $request->file('constancia')->store('constancias-financieras', 'local');
            abort_unless($ruta, 500, 'No se pudo guardar la constancia.');
            $registro->forceFill(['constancia_path' => $ruta])->save();
            activity()->performedOn($registro)->causedBy($request->user())
                ->withProperties(['reemplazo' => $anterior !== null])
                ->log('constancia_financiera_guardada');
        });

        return response()->noContent();
    }
}
