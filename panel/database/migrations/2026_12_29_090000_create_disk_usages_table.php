<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The most each disk held that day: what the forecast is made from.
        Schema::create('disk_usages', function (Blueprint $table) {
            $table->id();
            $table->date('day');
            $table->string('mount');
            $table->unsignedBigInteger('used');
            $table->unique(['day', 'mount']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('disk_usages');
    }
};
