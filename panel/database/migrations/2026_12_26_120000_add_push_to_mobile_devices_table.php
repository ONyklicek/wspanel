<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mobile_devices', function (Blueprint $table) {
            $table->string('push_relay')->nullable(); // where it registered: its key goes nowhere else
            $table->string('push_id', 64)->nullable();
            $table->text('push_key')->nullable(); // encrypted: lets the panel send through the relay
            $table->text('push_secret')->nullable(); // encrypted: the phone's key the content is sealed with
            $table->json('push_events')->nullable();
            $table->timestamp('push_sent_at')->nullable();
            $table->string('push_error', 300)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('mobile_devices', function (Blueprint $table) {
            $table->dropColumn(['push_relay', 'push_id', 'push_key', 'push_secret', 'push_events', 'push_sent_at', 'push_error']);
        });
    }
};
