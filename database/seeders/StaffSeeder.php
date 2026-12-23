<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class StaffSeeder extends Seeder
{
    /**
     * Local-only owner account for the Filament admin panel.
     * Its password is random and printed once, when the account is made.
     */
    public function run(): void
    {
        if (app()->isProduction()) {
            return;
        }

        $owner = User::query()->firstWhere('email', 'owner@creatif.space');
        if ($owner === null) {
            $password = Str::password(20, symbols: false);
            $owner = User::query()->make(['name' => 'Owner', 'email' => 'owner@creatif.space'])
                ->forceFill([
                    'password' => $password,
                    'is_staff' => true,
                    'email_verified_at' => now(),
                ]);
            $owner->save();
            $this->command?->warn("Staff account owner@creatif.space, password (shown once): {$password}");
        }

        $owner->assignRole('owner');
    }
}
