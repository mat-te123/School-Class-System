<?php

namespace Database\Seeders;

use App\Models\DetailNilaiSiswa;
use App\Models\KelasAsal;
use App\Models\MasterMataPelajaran;
use App\Models\NilaiLegerSiswa;
use App\Models\PaketMenuPilihan;
use App\Models\PeriodePendaftaran;
use App\Models\Siswa;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class SiswaSemuaKelasSeeder extends Seeder
{
    /**
     * Mengisi seluruh kelas asal yang tersedia agar total siswa sama dengan total kuota
     * paket kelas yang tersedia pada periode aktif (masing-masing 36 siswa per kelas asal).
     */
    public function run(): void
    {
        $kelases = KelasAsal::orderBy('nama_kelas')->get();

        if ($kelases->isEmpty()) {
            $this->command?->warn('Tidak ada data kelas_asal.');

            return;
        }

        $periodeAktif = PeriodePendaftaran::where('is_active', true)->first();
        $totalKuotaTersedia = $periodeAktif
            ? (int) PaketMenuPilihan::where('periode_id', $periodeAktif->id)->where('is_active', true)->sum('kuota_kapasitas')
            : 252;

        $targetPerKelas = $kelases->count() > 0 && $totalKuotaTersedia > 0
            ? (int) ceil($totalKuotaTersedia / $kelases->count())
            : 36;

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

        $existingNisn = Siswa::withTrashed()->pluck('nisn')->flip()->all();
        $existingNis = Siswa::withTrashed()->pluck('nis')->flip()->all();

        $seq = 1;
        $totalCreated = 0;

        DB::transaction(function () use (
            $kelases,
            $targetPerKelas,
            $totalKuotaTersedia,
            $mapelKeyMap,
            $enamMapelKeys,
            $mapels,
            $hashedPassword,
            $faker,
            &$existingNisn,
            &$existingNis,
            &$seq,
            &$totalCreated
        ) {
            $currentTotal = Siswa::count();

            foreach ($kelases as $kelas) {
                $existingInKelas = Siswa::where('kelas_asal_id', $kelas->id)->count();
                $needed = max(0, $targetPerKelas - $existingInKelas);

                if ($totalKuotaTersedia > 0) {
                    $remainingGlobal = max(0, $totalKuotaTersedia - $currentTotal);
                    $needed = min($needed, $remainingGlobal);
                }

                for ($i = 0; $i < $needed; $i++) {
                    do {
                        $nisn = '007'.str_pad((string) $seq, 7, '0', STR_PAD_LEFT);
                        $nis = (string) (15000 + $seq);
                        $seq++;
                    } while (isset($existingNisn[$nisn]) || isset($existingNis[$nis]));

                    $existingNisn[$nisn] = true;
                    $existingNis[$nis] = true;

                    $siswa = Siswa::create([
                        'id' => (string) Str::uuid(),
                        'nisn' => $nisn,
                        'nis' => $nis,
                        'nama_lengkap' => strtoupper($faker->name()),
                        'kelas_asal_id' => $kelas->id,
                        'angkatan' => '2026',
                        'is_active' => true,
                        'password' => $hashedPassword,
                    ]);

                    foreach (['Ganjil', 'Genap'] as $semester) {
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
                            'semester' => $semester,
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

                    $currentTotal++;
                    $totalCreated++;
                }
            }
        });

        $this->command?->info("Berhasil membuat {$totalCreated} siswa baru. Total siswa sekarang: ".Siswa::count()." (target kuota kelas tersedia: {$totalKuotaTersedia}).");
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
