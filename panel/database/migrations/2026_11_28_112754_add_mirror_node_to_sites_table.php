<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A site left out of the mirror: the mirror node it belongs to (null =
     * copied to the mirror).
     */
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->string('mirror_node', 64)->nullable()->after('staging_of');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn('mirror_node');
        });
    }
};
