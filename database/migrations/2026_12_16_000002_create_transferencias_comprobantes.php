<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transferencias_comprobantes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('comprobante_id')->constrained('comprobantes')->restrictOnDelete();
            $table->foreignId('solicitante_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('revisor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('origen', 10);
            $table->string('destino', 10);
            $table->string('estado', 12)->default('pendiente');
            $table->text('motivo');
            $table->text('motivo_revision')->nullable();
            $table->timestamp('revisado_en')->nullable();
            $table->timestamps();
            $table->index(['comprobante_id', 'estado']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transferencias_comprobantes');
    }
};
