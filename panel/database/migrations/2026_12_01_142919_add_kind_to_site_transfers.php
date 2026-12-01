<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Where a transfer comes from: another WSPanel (its link) or another server over SSH. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_transfers', function (Blueprint $table) {
            $table->string('kind')->default('wspanel')->after('domain');
        });
    }

    public function down(): void
    {
        Schema::table('site_transfers', function (Blueprint $table) {
            $table->dropColumn('kind');
        });
    }
};
