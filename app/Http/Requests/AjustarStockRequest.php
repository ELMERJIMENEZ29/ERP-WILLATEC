<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

// Valida una solicitud de ajuste manual de existencias.
class AjustarStockRequest extends FormRequest
{
    // Este formulario no impone una comprobacion adicional de permisos.
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    // Exige un saldo no negativo y admite una observacion.
    public function rules(): array
    {
        return [
            'nuevo_stock' => ['required', 'numeric', 'min:0'],
            'observacion' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
