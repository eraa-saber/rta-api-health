<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per status change only (went down / recovered), never per check,
 * so the table stays small.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('api_health_logs', function (Blueprint $table) {
            $table->id();
            $table->string('monitor', 100);
            $table->string('status', 20); // down | up
            $table->string('error_source', 30)->nullable();
            $table->text('error')->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->unsignedInteger('response_ms')->nullable();
            $table->text('body_excerpt')->nullable();
            $table->unsignedInteger('downtime_seconds')->nullable(); // set on recovery rows
            $table->boolean('alert_sent')->default(false);
            $table->dateTime('checked_at');

            $table->index(['monitor', 'checked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_health_logs');
    }
};
