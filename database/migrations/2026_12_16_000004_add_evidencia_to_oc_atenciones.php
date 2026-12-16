<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('oc_atenciones', function (Blueprint $tabla): void {
            $tabla->string('receptor_entrega')->nullable();
            $tabla->string('lugar_entrega')->nullable();
            $tabla->string('evidencia_entrega_path')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('oc_atenciones', fn (Blueprint $tabla) => $tabla->dropColumn(['receptor_entrega', 'lugar_entrega', 'evidencia_entrega_path']));
    }
};
