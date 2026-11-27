<?php

use App\Enums\LeaseDocumentSlot;
use App\Models\LeaseDocument;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dokumentenplatzhalter (Konzept.md "#### Dokumente"): ein Dokument eines Mietvertrags
 * kann einen Platzhalter belegen (höchstens eins je Platzhalter) oder ist ein weiteres
 * Dokument mit Beschreibung. Je Mietvertrag lässt sich die Prüfung eines Platzhalters
 * abschalten, je Gruppe ein- und ausschalten und ihr Beginn einstellen.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lease_documents', function (Blueprint $table) {
            $table->string('slot', LeaseDocumentSlot::MAX_LENGTH)->nullable()->after('lease_id');
            $table->string('description', LeaseDocument::DESCRIPTION_MAX_LENGTH)->nullable()->after('original_name');
            $table->unique(['lease_id', 'slot']);
        });

        Schema::create('lease_document_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lease_id')->constrained()->cascadeOnDelete();
            $table->string('slot', LeaseDocumentSlot::MAX_LENGTH);
            $table->boolean('active');
            $table->timestamps();
            $table->unique(['lease_id', 'slot']);
        });

        Schema::create('group_document_warnings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->constrained()->cascadeOnDelete();
            $table->string('slot', LeaseDocumentSlot::MAX_LENGTH);
            $table->boolean('active');
            $table->string('warning_start', LeaseDocumentSlot::MAX_LENGTH);
            $table->timestamps();
            $table->unique(['group_id', 'slot']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('group_document_warnings');
        Schema::dropIfExists('lease_document_checks');

        Schema::table('lease_documents', function (Blueprint $table) {
            $table->dropUnique(['lease_id', 'slot']);
            $table->dropColumn(['slot', 'description']);
        });
    }
};
