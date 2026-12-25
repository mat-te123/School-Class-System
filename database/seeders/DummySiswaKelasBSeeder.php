<?php

namespace Database\Seeders;

use App\Models\DetailNilaiSiswa;
use App\Models\KelasAsal;
use App\Models\MasterMataPelajaran;
use App\Models\NilaiLegerSiswa;
use App\Models\Siswa;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class DummySiswaKelasBSeeder extends Seeder
{
    /**
     * Membuat data dummy siswa kelas X B beserta nilai leger dan detail nilai,
     * dengan jumlah siswa sama dengan kelas X A saat ini.
     */
    public function run(): void
    {
        $kelasB = KelasAsal::where('nama_kelas', 'X B')->first();
        if (! $kelasB) {
            $this->command?->warn('Kelas X B tidak ditemukan di tabel kelas_asal.');

            return;
        }

        $existingKelasB = Siswa::where('kelas_asal_id', $kelasB->id)->count();
        if ($existingKelasB > 0) {
            $this->command?->info("Kelas X B sudah memiliki {$existingKelasB} siswa.");

            return;
        }

        $kelasA = KelasAsal::where('nama_kelas', 'X A')->first();
        $targetCount = $kelasA
            ? Siswa::where('kelas_asal_id', $kelasA->id)->count()
            : Siswa::count();

        if ($targetCount <= 0) {
            $targetCount = 36;
        }

        $mapelKeyMap = [
            'paibp' => 'PAIBP',
            'pkn' => 'PKn',
            'bind' => 'B.IND',
            'mtk_u' => 'MTK-U',
            'ipa' => 'IPA',
            'ips' => 'IPS',
            'bing' => 'B.ING',
            'pjok' => 'PJOK',
            'infor' => 'INFOR',
            'senbud' => 'SEN&BUD',
            'mulok_bhs' => 'MULOK BHS',
        ];

        $enamMapelKeys = ['PAIBP', 'PKn', 'B.IND', 'MTK-U', 'IPA', 'IPS'];
        $mapels = MasterMataPelajaran::whereIn('kode_mapel', array_keys($mapelKeyMap))->get()->keyBy('kode_mapel');
        $hashedPassword = Hash::make('password');
        $faker = fake('id_ID');

        DB::transaction(function () use ($targetCount, $kelasB, $mapelKeyMap, $enamMapelKeys, $mapels, $hashedPassword, $faker) {
            for ($i = 1; $i <= $targetCount; $i++) {
                $nisn = '0091'.str_pad((string) $i, 6, '0', STR_PAD_LEFT);
                $nis = (string) (14000 + $i);

                $siswa = Siswa::create([
                    'id' => (string) Str::uuid(),
                    'nisn' => $nisn,
                    'nis' => $nis,
                    'nama_lengkap' => strtoupper($faker->name()),
                    'kelas_asal_id' => $kelasB->id,
                    'angkatan' => '2026',
                    'is_active' => true,
                    'password' => $hashedPassword,
                ]);

                $nilaiJson = [];
                foreach ($mapelKeyMap as $jsonKey) {
                    $nilaiJson[$jsonKey] = random_int(75, 96);
                }

                $rata6 = round(collect($enamMapelKeys)->avg(fn (string $k) => $nilaiJson[$k]), 2);
                $rataAll = round(collect($nilaiJson)->avg(), 2);

                $leger = NilaiLegerSiswa::create([
                    'id' => (string) Str::uuid(),
                    'siswa_id' => $siswa->id,
                    'tahun_ajaran' => '2024/2025',
                    'semester' => 'Genap',
                    'rata_6_mapel' => $rata6,
                    'rata_keseluruhan' => $rataAll,
                    'nilai_json' => $nilaiJson,
                ]);

                foreach ($mapelKeyMap as $kodeMapel => $jsonKey) {
                    $mapel = $mapels->get($kodeMapel);
                    if (! $mapel) {
                        continue;
                    }

                    $nilai = $nilaiJson[$jsonKey];
                    DetailNilaiSiswa::create([
                        'id' => (string) Str::uuid(),
                        'nilai_leger_siswa_id' => $leger->id,
                        'master_mata_pelajaran_id' => $mapel->id,
                        'nilai_angka' => $nilai,
                        'predikat' => $this->toPredikat($nilai),
                    ]);
                }
            }
        });

        $this->command?->info("Berhasil membuat {$targetCount} siswa dummy kelas X B beserta nilai leger.");
    }

    private function toPredikat(int $nilai): string
    {
        return match (true) {
            $nilai >= 92 => 'A',
            $nilai >= 83 => 'B',
            $nilai >= 75 => 'C',
            default => 'D',
        };
    }
}
