<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Apple In-App Purchase beside Creem and Google Play: the iPhone app sells
 * the same plans. (Rizal's yes, 23 Dec 2026.)
 *
 * A subscription is identified by its originalTransactionId, which stays
 * the same through renewals, plan changes and coming back later. Existing
 * rows are not touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->enum('provider', ['creem', 'google', 'apple'])->default('creem')->change();
        });
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->string('apple_original_transaction_id', 64)->nullable()->unique()->after('google_auto_renewing');
            $table->string('apple_transaction_id', 64)->nullable()->after('apple_original_transaction_id');
            $table->string('apple_product_id', 128)->nullable()->after('apple_transaction_id');
            $table->string('apple_environment', 16)->nullable()->after('apple_product_id');
            $table->boolean('apple_auto_renewing')->default(false)->after('apple_environment');
            // signedDate (ms) of the last notification applied: an older one arriving late changes nothing.
            $table->unsignedBigInteger('apple_signed_ms')->nullable()->after('apple_auto_renewing');
        });
    }

    /** Refuses (enum) while Apple rows exist: they are paid plans. */
    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropUnique(['apple_original_transaction_id']);
            $table->dropColumn([
                'apple_original_transaction_id', 'apple_transaction_id', 'apple_product_id',
                'apple_environment', 'apple_auto_renewing', 'apple_signed_ms',
            ]);
        });
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->enum('provider', ['creem', 'google'])->default('creem')->change();
        });
    }
};
