<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['pagos', 'cobros'] as $tabla) {
            Schema::table($tabla, fn (Blueprint $table) => $table->string('constancia_path')->nullable());
        }
    }

    public function down(): void
    {
        foreach (['pagos', 'cobros'] as $tabla) {
            Schema::table($tabla, fn (Blueprint $table) => $table->dropColumn('constancia_path'));
        }
    }
};
