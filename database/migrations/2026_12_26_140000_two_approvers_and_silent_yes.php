<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two people who both have to say yes, and "no answer means yes" (Rizal 26 Dec
 * 2026). Additive; both are off until the owner sets them up per client.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_labels', function (Blueprint $table) {
            $table->string('second_approver_email')->nullable();
            $table->string('second_approver_name', 120)->nullable();
            $table->boolean('silent_yes')->default(false);
        });
        Schema::table('social_approval_links', function (Blueprint $table) {
            $table->string('second_approver_email')->nullable()->index();
            $table->timestamp('silent_yes_at')->nullable();
            $table->string('silent_yes_by')->nullable();
        });
        Schema::table('social_posts', function (Blueprint $table) {
            $table->json('first_yes')->nullable();
            // What the client was told about this post, when silence may count (App\Support\SilentYes).
            $table->json('told')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('client_labels', fn (Blueprint $table) => $table->dropColumn(['second_approver_email', 'second_approver_name', 'silent_yes']));
        Schema::table('social_approval_links', function (Blueprint $table) {
            $table->dropIndex(['second_approver_email']);
            $table->dropColumn(['second_approver_email', 'silent_yes_at', 'silent_yes_by']);
        });
        Schema::table('social_posts', fn (Blueprint $table) => $table->dropColumn(['first_yes', 'told']));
    }
};
