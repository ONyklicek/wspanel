<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A site's user on the server's OpenSearch, and how many of a client's sites may have one. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->boolean('opensearch')->default(false);
        });
        Schema::table('packages', function (Blueprint $table) {
            $table->unsignedInteger('max_opensearch_sites')->nullable()->after('max_meilisearch_mb');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn('opensearch');
        });
        Schema::table('packages', function (Blueprint $table) {
            $table->dropColumn('max_opensearch_sites');
        });
    }
};
