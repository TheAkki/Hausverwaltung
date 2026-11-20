<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Konzept.md "#### Template": "In jeden Template können jeweils eine Bilddatei für Header
 * und Footer hochgeladen werden. Außerdem sollen auch andere Bild-Dateien hochgeladen
 * werden können, die im Template eingefügt werden können." Das Fußbild bekommt wie das
 * Kopfbild eine eigene Spalte, die weiteren Bilder eine eigene Tabelle mit einem Namen,
 * unter dem das Template sie anspricht ($images['name']).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_templates', function (Blueprint $table) {
            $table->string('footer_image_path')->nullable()->after('header_image_path');
        });

        Schema::create('billing_template_images', function (Blueprint $table) {
            $table->id();
            $table->foreignId('billing_template_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('file_path');
            $table->string('original_name')->nullable();
            $table->timestamps();

            $table->unique(['billing_template_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_template_images');

        Schema::table('billing_templates', function (Blueprint $table) {
            $table->dropColumn('footer_image_path');
        });
    }
};
