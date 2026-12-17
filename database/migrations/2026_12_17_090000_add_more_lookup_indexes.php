<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * More indexes on foreign keys that are used for lookups and grow with the
 * data: references of an entity, labels and hierarchy of the thesaurus,
 * replies to comments and values pointing to a concept.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('references', function (Blueprint $table) {
            // Reference::getByEntity(), references of an entity's attributes
            $table->index(['entity_id', 'attribute_id']);
            // Bibliography usage count, ON DELETE of a bibliography entry
            $table->index('bibliography_id');
        });

        Schema::table('th_concept_label', function (Blueprint $table) {
            // labels of a concept in a language (ThConcept::getLabel, tree)
            $table->index(['concept_id', 'language_id']);
        });

        Schema::table('th_concept_notes', function (Blueprint $table) {
            $table->index('concept_id');
        });

        Schema::table('th_broaders', function (Blueprint $table) {
            // concept hierarchy is walked in both directions
            $table->index('broader_id');
            $table->index('narrower_id');
        });

        Schema::table('attribute_values', function (Blueprint $table) {
            // ON DELETE of a concept, values using a concept
            $table->index('thesaurus_val');
        });

        Schema::table('comments', function (Blueprint $table) {
            $table->index('reply_to');
        });
    }

    public function down(): void
    {
        Schema::table('references', function (Blueprint $table) {
            $table->dropIndex(['entity_id', 'attribute_id']);
            $table->dropIndex(['bibliography_id']);
        });

        Schema::table('th_concept_label', function (Blueprint $table) {
            $table->dropIndex(['concept_id', 'language_id']);
        });

        Schema::table('th_concept_notes', function (Blueprint $table) {
            $table->dropIndex(['concept_id']);
        });

        Schema::table('th_broaders', function (Blueprint $table) {
            $table->dropIndex(['broader_id']);
            $table->dropIndex(['narrower_id']);
        });

        Schema::table('attribute_values', function (Blueprint $table) {
            $table->dropIndex(['thesaurus_val']);
        });

        Schema::table('comments', function (Blueprint $table) {
            $table->dropIndex(['reply_to']);
        });
    }
};
