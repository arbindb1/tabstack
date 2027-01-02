<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('database_connections', function (Blueprint $table) {
            // local, development, testing, staging or production.
            $table->string('environment')->nullable();
            // #rrggbb; overrides the environment's colour.
            $table->string('color', 7)->nullable();
            $table->boolean('read_only')->default(false);
            // require, verify-ca or verify-full; null leaves it to the driver.
            $table->string('ssl_mode')->nullable();
            $table->text('ssl_ca')->nullable();
            // The MySQL database or PostgreSQL schema chosen in the workspace.
            $table->text('active_schema')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('database_connections', function (Blueprint $table) {
            $table->dropColumn(['environment', 'color', 'read_only', 'ssl_mode', 'ssl_ca', 'active_schema']);
        });
    }
};
