<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Continuous profiling: per hour and endpoint, the requests, their time and
 * the sampled call stacks (collapsed "a;b;c" => samples) for flame graphs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_profile_hours', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->dateTime('hour');
            $table->string('endpoint', 400);
            $table->unsignedInteger('requests')->default(0);
            $table->unsignedBigInteger('ms')->default(0);
            $table->unsignedBigInteger('samples')->default(0);
            $table->json('stacks');
            $table->unique(['site_id', 'hour', 'endpoint']);
        });
        Schema::table('sites', function (Blueprint $table) {
            $table->unsignedSmallInteger('profile_period')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_profile_hours');
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn('profile_period');
        });
    }
};
