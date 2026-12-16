<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreCuentaPorCobrarRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'fecha_vencimiento' => ['nullable', 'date'],
            'entidad_estado' => ['sometimes', 'boolean'],
            'cobranza_automatica' => ['sometimes', 'boolean'],
            'correo_cobranza' => ['nullable', 'email', 'max:255', 'required_if:cobranza_automatica,true'],
            'observacion' => ['nullable', 'string', 'max:5000'],
        ];
    }
}
