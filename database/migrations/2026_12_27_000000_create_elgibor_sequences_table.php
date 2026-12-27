<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // MySQL/MariaDB default collations ignore case and trailing spaces: 'ABC'/'abc' would share a counter.
        // Binary NO PAD collations compare bytes (utf8mb4_bin is PAD SPACE). PostgreSQL/SQLite compare bytes already.
        $collation = match (Schema::getConnection()->getDriverName()) {
            'mariadb' => 'utf8mb4_nopad_bin',
            'mysql' => Schema::getConnection()->isMaria() ? 'utf8mb4_nopad_bin' : 'utf8mb4_0900_bin',
            default => null,
        };

        Schema::create('elgibor_sequences', function (Blueprint $table) use ($collation) {
            $table->string('tenant', 64)->default('')->collation($collation);
            $table->string('key', 191)->collation($collation);
            $table->unsignedBigInteger('last_value');
            $table->timestamps();
            // The only unique key (no surrogate id): the upsert's conflict target and the only lookup.
            $table->primary(['tenant', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('elgibor_sequences');
    }
};
