<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Keys compare bytes, as in elgibor_sequences: MySQL/MariaDB default collations ignore case and trailing spaces.
        $db = Schema::getConnection();
        $collation = match (true) {
            $db->getDriverName() === 'mariadb', $db->getDriverName() === 'mysql' && $db->isMaria() => 'utf8mb4_nopad_bin',
            $db->getDriverName() === 'mysql' => version_compare($db->getServerVersion(), '8.0.17', '>=') ? 'utf8mb4_0900_bin' : 'utf8mb4_bin',
            default => null,
        };

        Schema::create('elgibor_lifecycle_history', function (Blueprint $table) use ($collation) {
            $table->id();
            $table->string('tenant', 64)->default('')->collation($collation);
            $table->string('subject_type', 191)->collation($collation);
            $table->string('subject_id', 64)->collation($collation); // string: integer and UUID keys
            $table->string('field', 64);
            $table->string('action', 64);
            $table->string('from_state', 64)->nullable();
            $table->string('to_state', 64);
            $table->text('reason')->nullable();
            $table->string('actor_type', 191)->nullable();
            $table->string('actor_id', 64)->nullable();
            $table->timestamp('created_at');
            // A record's timeline (lifecycleHistory(): subject, ordered by id) and per-tenant reporting by time.
            $table->index(['subject_type', 'subject_id', 'id']);
            $table->index(['tenant', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('elgibor_lifecycle_history');
    }
};
