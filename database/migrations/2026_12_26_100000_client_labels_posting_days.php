<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The weekdays a client posts (ISO 1-7), so an empty one can show (App\Support\PostingDays). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_labels', function (Blueprint $table) {
            $table->json('posting_days')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('client_labels', function (Blueprint $table) {
            $table->dropColumn('posting_days');
        });
    }
};
