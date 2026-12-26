<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A client says yes or no to a draft's idea before it is designed (Rizal 26 Dec 2026). Additive. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_posts', function (Blueprint $table) {
            // {state: asked|yes|no, label: id, note, by, at}
            $table->json('idea')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('social_posts', fn (Blueprint $table) => $table->dropColumn('idea'));
    }
};
