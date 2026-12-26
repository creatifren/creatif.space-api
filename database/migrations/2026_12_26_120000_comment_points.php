<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Where on the picture a client pointed when asking for a change (Rizal 26 Dec 2026). Additive; the words are in `body` too. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_post_comments', function (Blueprint $table) {
            $table->json('points')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('social_post_comments', function (Blueprint $table) {
            $table->dropColumn('points');
        });
    }
};
