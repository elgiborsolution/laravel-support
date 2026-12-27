<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('elgibor_sequences', function (Blueprint $table) {
            $table->id();
            $table->string('tenant', 64)->default('');
            $table->string('key', 191);
            $table->unsignedBigInteger('last_value');
            $table->timestamps();
            $table->unique(['tenant', 'key']); // the upsert's conflict target and the only lookup
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('elgibor_sequences');
    }
};
