<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_log', function (Blueprint $table) {
            $table->uuid('id')->primary(); // the same on both servers of a mirror
            $table->string('event', 32); // problems | resolved | deploys | test
            $table->string('why', 32)->default(''); // NotificationLog::WHY
            $table->foreignId('client_id')->nullable()->constrained()->nullOnDelete(); // whose matter it is, null = the server's
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete(); // who it went to
            $table->string('channel', 32)->default(''); // a channel's type, or push
            $table->string('channel_name')->default('');
            $table->text('title');
            $table->text('body');
            $table->string('status', 16); // NotificationLog::STATUSES
            $table->text('error')->nullable();
            $table->string('server')->default(''); // which node of a mirror sent it
            $table->timestamps();
            $table->index('created_at');
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_log');
    }
};
