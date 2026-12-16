<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ConfirmarOcAtencionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $yaEntregada = $this->route('ocAtencion')?->estado === \App\Models\OcAtencion::ESTADO_ENTREGADO;
        $requerido = $yaEntregada ? 'nullable' : 'required';

        return [
            'fecha_entrega' => [$requerido, 'date'],
            'receptor_entrega' => [$requerido, 'string', 'max:255'],
            'lugar_entrega' => [$requerido, 'string', 'max:255'],
            'evidencia_entrega' => [$requerido, 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
            'observacion' => ['nullable', 'string'],
        ];
    }
}
