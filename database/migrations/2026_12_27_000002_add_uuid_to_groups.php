<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Dauerhafte Kennung einer Benutzergruppe (Konzept.md "#### Hinzufügen oder Ersetzen"):
 * Sie geht mit ins Backup, damit ein Benutzer-Import beim Ersetzen dieselbe Gruppe
 * wiederfindet – auch nach einer Umbenennung oder auf einem anderen Server.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('groups', function (Blueprint $table) {
            $table->uuid('uuid')->nullable()->unique();
        });

        foreach (DB::table('groups')->whereNull('uuid')->pluck('id') as $id) {
            DB::table('groups')->where('id', $id)->update(['uuid' => (string) Str::uuid()]);
        }
    }

    public function down(): void
    {
        Schema::table('groups', function (Blueprint $table) {
            $table->dropUnique(['uuid']);
            $table->dropColumn('uuid');
        });
    }
};
