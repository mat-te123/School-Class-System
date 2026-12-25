<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class KelasAsalSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $kelases = [
            ['nama_kelas' => 'X A'],
            ['nama_kelas' => 'X B'],
            ['nama_kelas' => 'X C'],
            ['nama_kelas' => 'X D'],
            ['nama_kelas' => 'X E'],
            ['nama_kelas' => 'X F'],
            ['nama_kelas' => 'X G'],
        ];

        $now = now();
        foreach ($kelases as $k) {
            $existing = DB::table('kelas_asal')->where('nama_kelas', $k['nama_kelas'])->first();

            if ($existing) {
                DB::table('kelas_asal')
                    ->where('id', $existing->id)
                    ->update([
                        'tingkat' => 'X',
                        'updated_at' => $now,
                    ]);
            } else {
                DB::table('kelas_asal')->insert([
                    'id' => (string) Str::uuid(),
                    'nama_kelas' => $k['nama_kelas'],
                    'tingkat' => 'X',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }
}
