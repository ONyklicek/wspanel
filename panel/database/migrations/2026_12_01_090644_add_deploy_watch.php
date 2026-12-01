<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How a deploy did: its site before and after (5xx, p95, new errors), the
 * verdict, and whether the site goes back by itself when a deploy is bad.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deployments', function (Blueprint $table) {
            $table->json('watch')->nullable();
            $table->dateTime('watched_at')->nullable();
        });
        Schema::table('sites', function (Blueprint $table) {
            $table->boolean('rollback_on_regression')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('deployments', function (Blueprint $table) {
            $table->dropColumn(['watch', 'watched_at']);
        });
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn('rollback_on_regression');
        });
    }
};
