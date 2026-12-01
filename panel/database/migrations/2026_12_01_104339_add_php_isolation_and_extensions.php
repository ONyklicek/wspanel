<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-site PHP: the extensions a site turns on for itself, whether it runs in
 * its own PHP-FPM, and the package limits of that PHP-FPM.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->json('php_extensions')->nullable();
            $table->boolean('php_isolated')->default(false);
        });
        Schema::table('packages', function (Blueprint $table) {
            $table->unsignedInteger('php_memory_mb')->nullable()->after('fpm_children');
            $table->unsignedInteger('php_cpu_percent')->nullable()->after('php_memory_mb');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn(['php_extensions', 'php_isolated']);
        });
        Schema::table('packages', function (Blueprint $table) {
            $table->dropColumn(['php_memory_mb', 'php_cpu_percent']);
        });
    }
};
