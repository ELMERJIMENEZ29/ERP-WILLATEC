<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['licencias', 'hostings'] as $table) {
            Schema::table($table, function (Blueprint $schema) {
                $schema->boolean('recordatorios_activos')->default(true);
            });
        }
    }

    public function down(): void
    {
        foreach (['licencias', 'hostings'] as $table) {
            Schema::table($table, function (Blueprint $schema) {
                $schema->dropColumn('recordatorios_activos');
            });
        }
    }
};
