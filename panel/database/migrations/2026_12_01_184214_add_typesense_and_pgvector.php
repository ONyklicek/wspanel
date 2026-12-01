<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A site's own Typesense (its memory), the package's limit of it, and pgvector in a PostgreSQL database. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->unsignedInteger('typesense_mb')->nullable();
        });
        Schema::table('packages', function (Blueprint $table) {
            $table->unsignedInteger('max_typesense_mb')->nullable()->after('max_meilisearch_mb');
        });
        Schema::table('databases', function (Blueprint $table) {
            $table->boolean('pgvector')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn('typesense_mb');
        });
        Schema::table('packages', function (Blueprint $table) {
            $table->dropColumn('max_typesense_mb');
        });
        Schema::table('databases', function (Blueprint $table) {
            $table->dropColumn('pgvector');
        });
    }
};
