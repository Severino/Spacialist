<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes for the columns used to look up entities, their values and
 * comments. PostgreSQL does not index foreign keys on its own, so these
 * lookups were sequential scans that got slower with every entity, which
 * made e.g. large imports take minutes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('entities', function (Blueprint $table) {
            // Entity::getFromPath() starts from the name
            $table->index('name');
            // children of an entity, ordered by rank (tree, max(rank) on create)
            $table->index(['root_entity_id', 'rank']);
            $table->index('entity_type_id');
        });

        Schema::table('attribute_values', function (Blueprint $table) {
            $table->index(['entity_id', 'attribute_id']);
            $table->index('attribute_id');
            // used by ON DELETE CASCADE when an entity is deleted
            $table->index('entity_val');
        });

        Schema::table('comments', function (Blueprint $table) {
            $table->index(['commentable_id', 'commentable_type']);
        });
    }

    public function down(): void
    {
        Schema::table('entities', function (Blueprint $table) {
            $table->dropIndex(['name']);
            $table->dropIndex(['root_entity_id', 'rank']);
            $table->dropIndex(['entity_type_id']);
        });

        Schema::table('attribute_values', function (Blueprint $table) {
            $table->dropIndex(['entity_id', 'attribute_id']);
            $table->dropIndex(['attribute_id']);
            $table->dropIndex(['entity_val']);
        });

        Schema::table('comments', function (Blueprint $table) {
            $table->dropIndex(['commentable_id', 'commentable_type']);
        });
    }
};
