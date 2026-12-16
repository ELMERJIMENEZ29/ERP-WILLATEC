<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['cuentas_por_pagar' => 'cuotas_explicitas', 'cuentas_por_cobrar' => 'cuotas_explicitas', 'pagos' => 'asignaciones_cuotas', 'cobros' => 'asignaciones_cuotas'] as $tabla => $campo) {
            Schema::table($tabla, fn (Blueprint $table) => $table->json($campo)->nullable());
        }
    }

    public function down(): void
    {
        foreach (['cuentas_por_pagar' => 'cuotas_explicitas', 'cuentas_por_cobrar' => 'cuotas_explicitas', 'pagos' => 'asignaciones_cuotas', 'cobros' => 'asignaciones_cuotas'] as $tabla => $campo) {
            Schema::table($tabla, fn (Blueprint $table) => $table->dropColumn($campo));
        }
    }
};
