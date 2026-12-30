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
        Schema::create('saved_queries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Null means the query is offered on all of the user's connections.
            $table->foreignId('database_connection_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('note', 1000)->nullable();
            $table->longText('sql_body');
            $table->unsignedInteger('use_count')->default(0);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('saved_queries');
    }
};
