<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Files uploaded through the app. With `sudo cipi aws storage <app> on`
     * they live in the app's own S3 bucket, which both the server and the
     * function reach: avatars/ is public, documents/ is private.
     */
    public function up(): void
    {
        Schema::create('uploads', function (Blueprint $table) {
            $table->id();
            $table->string('disk', 32);
            $table->string('path', 512);
            $table->string('original_name', 255);
            $table->unsignedBigInteger('size');
            $table->string('visibility', 8);
            $table->string('uploaded_on', 16);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('uploads');
    }
};
