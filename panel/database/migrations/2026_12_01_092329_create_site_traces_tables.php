<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tracing: per hour and endpoint, where the time went (SQL, HTTP, cache,
 * views), the slowest query shapes and services, N+1 queries; and a few
 * slowest requests kept whole for a waterfall.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_trace_hours', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->dateTime('hour');
            $table->string('endpoint', 400);
            $table->unsignedInteger('requests')->default(0);
            $table->unsignedBigInteger('ms')->default(0);
            $table->json('by_type');
            $table->json('queries');
            $table->json('hosts');
            $table->json('n1');
            $table->unique(['site_id', 'hour', 'endpoint']);
        });
        Schema::create('site_traces', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->string('endpoint', 400);
            $table->dateTime('at');
            $table->unsignedInteger('ms');
            $table->unsignedSmallInteger('status')->default(0);
            $table->unsignedBigInteger('memory')->default(0);
            $table->json('spans');
            $table->index(['site_id', 'at']);
        });
        Schema::table('sites', function (Blueprint $table) {
            $table->unsignedTinyInteger('trace_ratio')->default(0);
            $table->unsignedInteger('trace_slow')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_traces');
        Schema::dropIfExists('site_trace_hours');
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn(['trace_ratio', 'trace_slow']);
        });
    }
};
