<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreCobroRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'asignaciones_cuotas' => ['sometimes', 'array', 'max:120'],
            'asignaciones_cuotas.*.cuota' => ['required', 'integer', 'min:1', 'distinct'],
            'asignaciones_cuotas.*.monto' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'constancia' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
            'fecha_cobro' => ['nullable', 'date'],
            'monto' => ['required', 'numeric', 'gt:0'],
            'moneda_id' => ['nullable', 'integer', 'exists:monedas,id'],
            'tipo_cambio' => ['nullable', 'numeric', 'gt:0'],
            'metodo_cobro' => ['nullable', 'string', 'max:50'],
            'referencia' => ['nullable', 'string', 'max:120'],
            'idempotency_key' => ['nullable', 'string', 'max:120'],
            'observacion' => ['nullable', 'string', 'max:5000'],
        ];
    }
}
