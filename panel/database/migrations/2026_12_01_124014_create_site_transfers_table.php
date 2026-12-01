<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Sites moving in from another WSPanel server (Server → Přenos webů). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_transfers', function (Blueprint $table) {
            $table->id();
            $table->string('domain');
            $table->string('source');
            $table->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status')->default('queued');
            $table->string('phase')->default('copy');
            $table->json('plan')->nullable();
            $table->unsignedInteger('step')->default(0);
            $table->string('job_id')->nullable();
            $table->longText('blueprint')->nullable();
            $table->string('original_tls')->nullable();
            $table->json('notes')->nullable();
            $table->json('stats')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamp('switched_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['domain', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_transfers');
    }
};
