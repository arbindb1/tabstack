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
        Schema::table('tabs', function (Blueprint $table) {
            // The database or schema the tab was opened in; null is the default one.
            $table->string('schema_name')->nullable();
            // View state of a table tab: filters, sort and the data/structure view.
            $table->text('state')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tabs', function (Blueprint $table) {
            $table->dropColumn(['schema_name', 'state']);
        });
    }
};
