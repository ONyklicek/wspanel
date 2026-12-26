<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mobile_devices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('platform', 20);
            $table->string('model', 100)->nullable();
            $table->string('app_version', 40)->nullable();
            $table->string('ability', 20);
            $table->string('public_key', 100)->unique(); // P-256 point, base64: signs every request
            $table->string('confirm_key', 100)->unique(); // the same behind Face ID: signs dangerous actions
            $table->char('verification_code', 6);
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->string('last_ip', 45)->nullable();
            $table->timestamps();
        });
        Schema::create('mobile_pairings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('code_hash', 64)->unique(); // SHA-256; the code is only in the QR code
            $table->string('ability', 20);
            $table->foreignUuid('device_id')->nullable()->constrained('mobile_devices')->nullOnDelete();
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_pairings');
        Schema::dropIfExists('mobile_devices');
    }
};
