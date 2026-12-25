<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class UserSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $adminRole = DB::table('roles')->where('name', 'admin')->first();
        $guruRole = DB::table('roles')->where('name', 'guru_bk')->first();

        $users = [
            [
                'username' => 'admin',
                'role_id' => $adminRole?->id,
                'role' => 'admin',
            ],
            [
                'username' => 'guru_bk',
                'role_id' => $guruRole?->id,
                'role' => 'guru_bk',
            ],
        ];

        $now = now();
        $hashedPassword = Hash::make('password');

        foreach ($users as $user) {
            $existing = DB::table('users')->where('username', $user['username'])->first();

            if ($existing) {
                DB::table('users')
                    ->where('id', $existing->id)
                    ->update([
                        'role_id' => $user['role_id'],
                        'password' => $hashedPassword,
                        'role' => $user['role'],
                        'is_active' => true,
                        'updated_at' => $now,
                    ]);
            } else {
                DB::table('users')->insert([
                    'id' => (string) Str::uuid(),
                    'username' => $user['username'],
                    'role_id' => $user['role_id'],
                    'password' => $hashedPassword,
                    'role' => $user['role'],
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }
}
