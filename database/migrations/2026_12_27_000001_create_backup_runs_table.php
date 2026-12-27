<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Backup-Läufe (Konzept.md "### Große Backups und Wiederherstellen"): ein Export oder
 * Import im Hintergrund samt Upload in Teilen, Status, Fortschritt und Ergebnis. Ein
 * Lauf ohne Benutzer stammt von Artisan (backup:export, backup:import) auf dem Server.
 * Ein Passwort steht hier nie.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backup_runs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('type');
            $table->string('mode')->nullable();
            $table->string('status');
            $table->boolean('is_full')->default(false);
            $table->boolean('encrypted')->default(false);
            $table->unsignedTinyInteger('progress')->default(0);
            $table->text('message')->nullable();
            $table->string('file_path')->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->unsignedInteger('chunk_size')->nullable();
            $table->unsignedInteger('chunks_received')->default(0);
            $table->string('fingerprint', 64)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index(['status', 'is_full']);
            $table->index('fingerprint');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backup_runs');
    }
};
