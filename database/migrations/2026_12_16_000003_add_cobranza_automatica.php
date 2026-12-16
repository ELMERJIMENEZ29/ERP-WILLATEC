<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cheque_alertas_enviadas', fn (Blueprint $tabla) => $tabla->json('historial_correo')->nullable());
        Schema::table('cuentas_por_cobrar', function (Blueprint $tabla): void {
            $tabla->string('correo_cobranza')->nullable();
            $tabla->boolean('entidad_estado')->default(false);
            $tabla->boolean('cobranza_automatica')->default(false);
        });
        Schema::create('comunicaciones_cobranza', function (Blueprint $tabla): void {
            $tabla->id();
            $tabla->foreignId('cuenta_por_cobrar_id')->constrained('cuentas_por_cobrar')->restrictOnDelete();
            $tabla->string('clave', 100)->unique();
            $tabla->string('tipo', 20);
            $tabla->string('destinatario');
            $tabla->string('asunto');
            $tabla->string('estado', 12);
            $tabla->unsignedSmallInteger('intentos')->default(0);
            $tabla->string('error')->nullable();
            $tabla->timestamps();
        });
    }

    public function down(): void
    {
        Schema::table('cheque_alertas_enviadas', fn (Blueprint $tabla) => $tabla->dropColumn('historial_correo'));
        Schema::dropIfExists('comunicaciones_cobranza');
        Schema::table('cuentas_por_cobrar', fn (Blueprint $tabla) => $tabla->dropColumn(['correo_cobranza', 'entidad_estado', 'cobranza_automatica']));
    }
};
