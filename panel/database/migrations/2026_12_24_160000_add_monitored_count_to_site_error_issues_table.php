<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** How many occurrences of an issue the outside monitoring already has. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_error_issues', function (Blueprint $table) {
            $table->unsignedBigInteger('monitored_count')->default(0)->after('count');
        });
    }

    public function down(): void
    {
        Schema::table('site_error_issues', function (Blueprint $table) {
            $table->dropColumn('monitored_count');
        });
    }
};
