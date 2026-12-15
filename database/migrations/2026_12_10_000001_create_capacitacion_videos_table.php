<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('capacitacion_videos', function (Blueprint $table): void {
            $table->id();
            $table->string('titulo', 180);
            $table->text('descripcion');
            $table->string('modulo', 80);
            $table->string('proceso_key', 120);
            $table->string('video_path');
            $table->string('video_mime', 100);
            $table->unsignedBigInteger('video_size');
            $table->boolean('activo')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['modulo', 'proceso_key', 'activo']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('capacitacion_videos');
    }
};
