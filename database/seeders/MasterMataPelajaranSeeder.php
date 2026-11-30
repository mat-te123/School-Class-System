<?php

namespace Database\Seeders;

use App\Models\MasterMataPelajaran;
use Illuminate\Database\Seeder;

class MasterMataPelajaranSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $subjects = [
            ['kode_mapel' => 'paibp', 'nama_mapel' => 'Pendidikan Agama Islam dan Budi Pekerti', 'kelompok_mapel' => 'umum'],
            ['kode_mapel' => 'pkn', 'nama_mapel' => 'Pendidikan Pancasila dan Kewarganegaraan', 'kelompok_mapel' => 'umum'],
            ['kode_mapel' => 'bind', 'nama_mapel' => 'Bahasa Indonesia', 'kelompok_mapel' => 'umum'],
            ['kode_mapel' => 'mtk_u', 'nama_mapel' => 'Matematika Umum', 'kelompok_mapel' => 'umum'],
            ['kode_mapel' => 'ipa', 'nama_mapel' => 'Ilmu Pengetahuan Alam', 'kelompok_mapel' => 'umum'],
            ['kode_mapel' => 'ips', 'nama_mapel' => 'Ilmu Pengetahuan Sosial', 'kelompok_mapel' => 'umum'],
            ['kode_mapel' => 'bing', 'nama_mapel' => 'Bahasa Inggris', 'kelompok_mapel' => 'umum'],
            ['kode_mapel' => 'pjok', 'nama_mapel' => 'Pendidikan Jasmani, Olahraga, dan Kesehatan', 'kelompok_mapel' => 'umum'],
            ['kode_mapel' => 'infor', 'nama_mapel' => 'Informatika', 'kelompok_mapel' => 'umum'],
            ['kode_mapel' => 'senbud', 'nama_mapel' => 'Seni Budaya', 'kelompok_mapel' => 'umum'],
            ['kode_mapel' => 'mulok_bhs', 'nama_mapel' => 'Muatan Lokal Bahasa', 'kelompok_mapel' => 'muatan_lokal'],
        ];

        foreach ($subjects as $subject) {
            MasterMataPelajaran::withTrashed()->updateOrCreate(
                ['kode_mapel' => $subject['kode_mapel']],
                [
                    'nama_mapel' => $subject['nama_mapel'],
                    'kelompok_mapel' => $subject['kelompok_mapel'],
                    'is_active' => true,
                    'deleted_at' => null,
                ]
            );
        }
    }
}
