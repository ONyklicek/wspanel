<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A site's application errors, read from its logs: one issue per bug (the
 * agent's fingerprint), and the errors per hour (charts, deploy checks).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_error_issues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->string('fingerprint', 40);
            $table->string('level', 16);
            $table->string('type');
            $table->text('message');
            $table->string('location', 1000)->default('');
            $table->string('source', 16);
            $table->json('trace');
            $table->unsignedBigInteger('count')->default(0);
            $table->dateTime('first_seen');
            $table->dateTime('last_seen');
            $table->string('first_release', 64)->nullable();
            $table->string('last_release', 64)->nullable();
            $table->string('status', 16)->default('open'); // open | resolved | ignored
            $table->dateTime('resolved_at')->nullable();
            $table->timestamps();
            $table->unique(['site_id', 'fingerprint']);
            $table->index(['site_id', 'status', 'last_seen']);
        });
        Schema::create('site_error_hours', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->dateTime('hour');
            $table->unsignedInteger('errors')->default(0);
            $table->unsignedInteger('warnings')->default(0);
            $table->unique(['site_id', 'hour']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_error_hours');
        Schema::dropIfExists('site_error_issues');
    }
};
