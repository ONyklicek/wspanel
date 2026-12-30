<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('game_servers', function (Blueprint $table) {
            $table->boolean('backup_stopped')->default(false); // stopped while it is backed up: nothing of the world is missing
        });
    }

    public function down(): void
    {
        Schema::table('game_servers', fn (Blueprint $table) => $table->dropColumn('backup_stopped'));
    }
};
