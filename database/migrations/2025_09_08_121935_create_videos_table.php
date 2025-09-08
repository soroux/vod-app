<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('videos', function (Blueprint $table) {
            $table->id();
            $table->string('original_name');
            $table->unsignedBigInteger('size_bytes');
            $table->string('mime'); // video/mp4
            $table->string('status')->index(); // pending, processing, ready, failed
            $table->string('storage_path'); // /var/media/{id}
            $table->json('meta')->nullable(); // durations, resolutions, errors
            $table->timestamps();
        });
    }
    public function down(): void {
        Schema::dropIfExists('videos');
    }
};

