<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('capacitacion_videos', function (Blueprint $table): void {
            $table->string('video_name', 255)->nullable()->after('video_path');
        });
    }

    public function down(): void
    {
        Schema::table('capacitacion_videos', function (Blueprint $table): void {
            $table->dropColumn('video_name');
        });
    }
};
