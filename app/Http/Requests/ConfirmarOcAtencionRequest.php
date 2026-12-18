<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

// Valida los datos de confirmacion de una atencion de orden de compra.
class ConfirmarOcAtencionRequest extends FormRequest
{
    // Este formulario no impone una comprobacion adicional de permisos.
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    // Admite una fecha de entrega y una observacion opcionales.
    public function rules(): array
    {
        return [
            'fecha_entrega' => ['nullable', 'date'],
            'observacion' => ['nullable', 'string'],
        ];
    }
}
