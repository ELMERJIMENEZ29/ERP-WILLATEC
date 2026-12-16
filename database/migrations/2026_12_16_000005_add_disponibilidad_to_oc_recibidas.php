<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('oc_recibidas', fn (Blueprint $tabla) => $tabla->boolean('disponibilidad_referencial')->nullable());
    }

    public function down(): void
    {
        Schema::table('oc_recibidas', fn (Blueprint $tabla) => $tabla->dropColumn('disponibilidad_referencial'));
    }
};
