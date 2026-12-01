<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How long the site's pages take: requests that were not static files, their
 * summed time and a histogram of response times (buckets per the agent's
 * edges), which add up across hours into percentiles.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_traffic_hourly', function (Blueprint $table) {
            $table->unsignedBigInteger('pages')->default(0);
            $table->unsignedBigInteger('pages_ms')->default(0);
            $table->json('latency')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('site_traffic_hourly', function (Blueprint $table) {
            $table->dropColumn(['pages', 'pages_ms', 'latency']);
        });
    }
};
