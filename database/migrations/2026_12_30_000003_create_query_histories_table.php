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
        Schema::create('query_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('database_connection_id')->constrained()->cascadeOnDelete();
            // Encrypted: statements can hold passwords and personal data.
            $table->longText('sql_body');
            $table->string('status', 10);
            $table->unsignedInteger('statement_count')->default(1);
            $table->unsignedBigInteger('row_count')->nullable();
            $table->decimal('elapsed_ms', 12, 2)->nullable();
            $table->text('error')->nullable();
            $table->timestamps();

            $table->index(['database_connection_id', 'id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('query_histories');
    }
};
