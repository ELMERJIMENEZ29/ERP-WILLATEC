<?php

namespace App\Http\Requests;

use App\Models\RequerimientoCompra;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// Valida las opciones al generar un requerimiento desde una orden recibida.
class GenerarRequerimientoDesdeOcRequest extends FormRequest
{
    // Este formulario no impone una comprobacion adicional de permisos.
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    // Comprueba la prioridad y el usuario asignado cuando se incluyen.
    public function rules(): array
    {
        return [
            'prioridad' => ['nullable', 'string', Rule::in([
                RequerimientoCompra::PRIORIDAD_BAJA,
                RequerimientoCompra::PRIORIDAD_NORMAL,
                RequerimientoCompra::PRIORIDAD_ALTA,
                RequerimientoCompra::PRIORIDAD_URGENTE,
            ])],
            'asignado_a' => ['nullable', 'integer', 'exists:users,id'],
            'observacion' => ['nullable', 'string'],
        ];
    }
}
