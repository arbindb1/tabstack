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
        Schema::create('transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('database_connection_id')->constrained()->cascadeOnDelete();
            // export or import.
            $table->string('kind', 10);
            // sql, csv, json or xlsx.
            $table->string('format', 10);
            // queued, running, done or failed.
            $table->string('status', 10)->default('queued');
            $table->unsignedTinyInteger('progress')->default(0);
            $table->string('message')->nullable();
            $table->text('options');
            // Paths on the local disk: the uploaded file, and the export made.
            $table->string('source_path')->nullable();
            $table->string('result_path')->nullable();
            $table->string('result_name')->nullable();
            $table->text('result')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['database_connection_id', 'id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('transfers');
    }
};
