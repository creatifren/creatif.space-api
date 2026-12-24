<?php

use App\Services\Analytics;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Our own and the test accounts, marked so reports leave them out
 * (Analytics::isInternal). Additive: two nullable columns; no account is
 * changed otherwise and none is deleted, and their emails stay as they were. The accounts are named by the
 * SHA-256 of their ulid, because this repository is public. Others later:
 * php artisan support:internal.
 */
return new class extends Migration
{
    /** Test accounts. */
    private const TESTERS = [
        'cacea0ba4de785aaee7f58f144baa29c217c9a139d2b840340d26864158bc53e',
        'ecd7c3b02f2762ff7aa8083694cb14dd638f5bbb8cf5823d36b4f729893a35d8',
        '38293b57d418285061a4c8373b835d0643d5a13bf72cbd73b3cc9dc0ee88c9d2',
        '77863b7da5b3bc5eaf5464bc5df90f76885ebc056163fabe364f616ad7f5d292',
        'eadf27a5c8b0858e5be53c3ea1b9837cd58f56d37d6496a25152767c237f3d6c',
        'e5f2e78c798f6d307f414f07987669fbffe24af78f4cb1c4c26ad409d8cf104b',
        '29d3f29eb49bc550dafb1790fdea30be713ad00d862fddb63e584fae91ca36a9',
        'b7d39f92c26a2a737258114255e799c3d04a722489bdba960f7f08bbc213fda8',
        '74c5143135e397da613ae3054d4d8d329a894fc7b37541839b40ebd1537690a3',
        '369140d286c5360439075c3ae6da9091e5af42c244d61797ea61fc3edeabfdf4',
        'f54eab390e14b1e41c393c50f9b01cbd0c2a4064d9dda9a5ab97309578a5e684',
        '61ac6424794f82eaec468bf5e701c2eec32dda9fb69e3783b1cc1fe2c1618068',
        '668e0ea4f7a41c514de36b7b1bdbec478971fd23562a7a33f9d9e5cf951d4242',
        '0461f7bbe4f165de989dacc4a55f54e5b2cb90126f34d80d1705cef7efd2a7e1',
        '1cd31368c1c48d2600170d94386d10f281ffbfb952bb225305fa72a4914f2dd6',
        '9867a1678d806f401c9744e63977e23fdd1247cf9bc247f870c4f883510de9fd',
        '270ab53fb645f454b0c2821102a6e3f70cfe0d2901b2a7ffbef58967379d2e21',
        'f8dc89eea8ad2d07d652adf533959c781886c62daa998b35fa973b7ea84d0140',
        '1a01296104fd110be4150beb408521cb4803360556e9bde60743b4877f5726da',
        '967fb6472ed42d5b14719b6c0189065ab4d274cb027659a1e5fef2c47ec607ee',
        'f9e9682ec73a271cfe2f5cba0a07b721c6af2617f27829494264387e7015289b',
        '1e90c346861e19c994c8d5e47de3259737c4a0edfbd2c55dff887cc563f5e7ac',
        'ce805585b3dd691823528d54b17d3af67efe5060ad79207957d4d8a95dcd555e',
        'f67fa19e632997410c78dd1b34ff4e368bcb28865e26aeef38bfc0570d027e55',
    ];

    private const OWNER = [
        '08252fb029eea1056c34139fb0674aaa6295bffed78ae453739ddf25cf8563ea',
        '6e38f35f9b36c7982cadaf0b0afb751c44c1993aed9ddc71828ba94bf7882a00',
    ];

    public function up(): void
    {
        // Each on its own, so a run that stopped halfway can be run again.
        foreach (['internal_at' => fn (Blueprint $t) => $t->timestamp('internal_at')->nullable(),
            'internal_note' => fn (Blueprint $t) => $t->string('internal_note', 40)->nullable()] as $column => $add) {
            if (! Schema::hasColumn('users', $column)) {
                Schema::table('users', fn (Blueprint $table) => $add($table));
            }
        }

        $notes = array_fill_keys(self::TESTERS, 'tester') + array_fill_keys(self::OWNER, 'owner');
        DB::table('users')->select(['id', 'ulid'])->orderBy('id')->chunkById(500, function ($rows) use ($notes): void {
            foreach ($rows as $row) {
                $note = $notes[hash('sha256', (string) $row->ulid)] ?? null;
                if ($note !== null) {
                    DB::table('users')->where('id', $row->id)->update(['internal_at' => now(), 'internal_note' => $note]);
                    // PostHog kept is_internal=false from their sign-up.
                    app(Analytics::class)->set((string) $row->ulid, ['is_internal' => true]);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['internal_at', 'internal_note']);
        });
    }
};
