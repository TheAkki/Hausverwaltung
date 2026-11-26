<?php

use App\Models\Tag;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tags (Konzept.md "#### Tags"): beliebig viele je Rechnung und Forderung, sichtbar je
 * Benutzergruppe. "name_key" ist der kleingeschriebene Name – so gibt es "Heizung" und
 * "heizung" in einer Gruppe nur einmal. Die Verknüpfungen hängen mit Fremdschlüsseln an
 * Tag und Datensatz und verschwinden mit ihnen.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tags', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->constrained()->cascadeOnDelete();
            $table->string('name', Tag::NAME_MAX_LENGTH);
            $table->string('name_key', Tag::NAME_MAX_LENGTH);
            $table->timestamps();
            $table->unique(['group_id', 'name_key']);
        });

        Schema::create('invoice_tag', function (Blueprint $table) {
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tag_id')->constrained()->cascadeOnDelete();
            $table->primary(['invoice_id', 'tag_id']);
            $table->index('tag_id');
        });

        Schema::create('settlement_claim_tag', function (Blueprint $table) {
            $table->foreignId('settlement_claim_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tag_id')->constrained()->cascadeOnDelete();
            $table->primary(['settlement_claim_id', 'tag_id']);
            $table->index('tag_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('settlement_claim_tag');
        Schema::dropIfExists('invoice_tag');
        Schema::dropIfExists('tags');
    }
};
