<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Prototype v1.32 → live, step 1 (Rizal "yess gass live", 20 Dec 2026).
 * Additive only: new nullable columns and new tables; nothing renamed or
 * dropped, so the current app keeps working while the new one is built.
 *
 * - client_labels.slug + share_ask — the Share plan link creatif.space/{handle}/{slug}
 *   (unique per user) and its one switch "Ask for approval". Backfill: a slug
 *   from each label's name (a-z 0-9 -, 3–30), a number added on a clash.
 * - social_approval_links.kind / slug / answer_hours — a fixed link for a
 *   label or one account; answer_hours = how long before its time a post
 *   must be approved (default 24). Old /a/{token} links keep working.
 * - social_accounts.share_slug + share_ask — Share plan for one account.
 * - social_post_versions — each version sent to the client, resent, or
 *   edited after approval and kept approved (kind).
 * - space_cards + space_hubs — the Space board (was "Board"): card
 *   positions and account circles, now only kept in the browser.
 * - integrations — Canva / Google Drive connections for Library import.
 * - files.source — upload / canva / drive.
 * - profiles.shown_account_ids — the accounts on the public portfolio.
 * - users.whats_new_seen_at — the one "What's new" screen for existing users.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_labels', function (Blueprint $table) {
            $table->string('slug', 30)->nullable()->after('name');
            $table->boolean('share_ask')->default(true)->after('report_email');
            $table->unique(['user_id', 'slug']);
        });

        Schema::table('social_accounts', function (Blueprint $table) {
            $table->string('share_slug', 30)->nullable();
            $table->boolean('share_ask')->default(true);
            $table->unique(['user_id', 'share_slug']);
        });

        Schema::table('social_approval_links', function (Blueprint $table) {
            $table->string('kind', 10)->nullable()->after('client_label_id');
            $table->string('slug', 30)->nullable()->after('kind');
            $table->unsignedSmallInteger('answer_hours')->default(24)->after('slug');
            $table->index(['user_id', 'slug']);
        });

        Schema::create('social_post_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('social_post_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            // sent · resent · edited_kept
            $table->string('kind', 16);
            $table->text('caption')->nullable();
            $table->json('media')->nullable();
            $table->json('captions_by_channel')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->unique(['social_post_id', 'version']);
        });

        Schema::create('space_cards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // A card is a post (draft or planned) or a free note.
            $table->foreignId('social_post_id')->nullable()->constrained()->cascadeOnDelete();
            $table->text('note')->nullable();
            $table->string('color', 9)->nullable();
            $table->integer('x')->default(0);
            $table->integer('y')->default(0);
            $table->timestamps();
            $table->unique(['user_id', 'social_post_id']);
        });

        Schema::create('space_hubs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_account_id')->constrained()->cascadeOnDelete();
            $table->integer('x')->default(0);
            $table->integer('y')->default(0);
            $table->timestamps();
            $table->unique(['user_id', 'social_account_id']);
        });

        Schema::create('integrations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // canva · google_drive
            $table->string('provider', 20);
            $table->string('account_name', 190)->nullable();
            $table->text('access_token');
            $table->text('refresh_token')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'provider']);
        });

        Schema::table('files', function (Blueprint $table) {
            $table->string('source', 16)->nullable();
        });

        Schema::table('profiles', function (Blueprint $table) {
            $table->json('shown_account_ids')->nullable();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('whats_new_seen_at')->nullable();
        });

        // Backfill: a Share plan slug for every existing label.
        DB::table('client_labels')->orderBy('id')->select(['id', 'user_id', 'name'])->chunkById(500, function ($labels) {
            foreach ($labels as $label) {
                DB::table('client_labels')->where('id', $label->id)->update([
                    'slug' => self::freeSlug((int) $label->user_id, (string) $label->name, (int) $label->id),
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('whats_new_seen_at'));
        Schema::table('profiles', fn (Blueprint $t) => $t->dropColumn('shown_account_ids'));
        Schema::table('files', fn (Blueprint $t) => $t->dropColumn('source'));
        Schema::dropIfExists('integrations');
        Schema::dropIfExists('space_hubs');
        Schema::dropIfExists('space_cards');
        Schema::dropIfExists('social_post_versions');
        Schema::table('social_approval_links', function (Blueprint $t) {
            $t->dropIndex(['user_id', 'slug']);
            $t->dropColumn(['kind', 'slug', 'answer_hours']);
        });
        Schema::table('social_accounts', function (Blueprint $t) {
            $t->dropUnique(['user_id', 'share_slug']);
            $t->dropColumn(['share_slug', 'share_ask']);
        });
        Schema::table('client_labels', function (Blueprint $t) {
            $t->dropUnique(['user_id', 'slug']);
            $t->dropColumn(['slug', 'share_ask']);
        });
    }

    /** a-z 0-9 -, 3–30 characters, unique among this user's labels and Spaces (same URL space). */
    private static function freeSlug(int $userId, string $name, int $id): string
    {
        $base = trim(Str::of(Str::ascii($name))->lower()->replaceMatches('/[^a-z0-9]+/', '-')->trim('-')->value(), '-');
        $base = mb_substr($base, 0, 26);
        if (mb_strlen($base) < 3) {
            $base = 'client-'.$id;
        }
        $slug = $base;
        $n = 2;
        while (DB::table('client_labels')->where('user_id', $userId)->where('slug', $slug)->where('id', '!=', $id)->exists()
            || DB::table('spaces')->where('user_id', $userId)->where('slug', $slug)->exists()) {
            $slug = mb_substr($base, 0, 26).'-'.$n++;
        }

        return $slug;
    }
};
