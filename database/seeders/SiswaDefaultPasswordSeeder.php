<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class SiswaDefaultPasswordSeeder extends Seeder
{
    /**
     * Mengisi password default ('password') dan mengaktifkan akun siswa yang belum memiliki password.
     */
    public function run(): void
    {
        $updated = DB::table('siswa')
            ->whereNull('deleted_at')
            ->where(function ($query) {
                $query->whereNull('password')
                    ->orWhere('password', '');
            })
            ->update([
                'password' => Hash::make('password'),
                'is_active' => true,
                'updated_at' => now(),
            ]);

        $this->command?->info("Berhasil mengisi password default untuk {$updated} data siswa.");
    }
}
