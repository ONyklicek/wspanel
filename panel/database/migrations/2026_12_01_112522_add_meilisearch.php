<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A site's own Meilisearch (its memory) and the package's limit of it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->unsignedInteger('meilisearch_mb')->nullable();
        });
        Schema::table('packages', function (Blueprint $table) {
            $table->unsignedInteger('max_meilisearch_mb')->nullable()->after('max_valkey_mb');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn('meilisearch_mb');
        });
        Schema::table('packages', function (Blueprint $table) {
            $table->dropColumn('max_meilisearch_mb');
        });
    }
};
