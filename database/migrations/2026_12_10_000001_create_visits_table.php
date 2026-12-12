<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per dashboard request, written by whoever served it: the
     * server, or a Lambda instance reaching the server's database on its
     * private address.
     */
    public function up(): void
    {
        Schema::create('visits', function (Blueprint $table) {
            $table->id();
            $table->string('runtime', 16)->index();
            $table->string('instance', 16);
            $table->boolean('cold_start')->default(false);
            $table->string('function_version', 32)->nullable();
            $table->string('host', 255);
            $table->string('path', 255);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('visits');
    }
};
