<?php

namespace Database\Seeders;

use App\Models\DetailNilaiSiswa;
use App\Models\MasterMataPelajaran;
use App\Models\NilaiLegerSiswa;
use App\Models\Siswa;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class LengkapiSemesterSiswaSeeder extends Seeder
{
    /**
     * Melengkapi data nilai semester (Ganjil & Genap) untuk seluruh siswa aktif.
     */
    public function run(): void
    {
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

        $siswaList = Siswa::with('nilaiLegerSiswa')->get();
        $createdLegers = 0;
        $createdDetails = 0;

        DB::transaction(function () use ($siswaList, $mapelKeyMap, $enamMapelKeys, $mapels, &$createdLegers, &$createdDetails) {
            foreach ($siswaList as $siswa) {
                $existingLegers = $siswa->nilaiLegerSiswa;
                $tahunAjaran = $existingLegers->first()?->tahun_ajaran ?? '2024/2025';
                $referenceJson = $existingLegers->first()?->nilai_json ?? [];

                foreach (['Ganjil', 'Genap'] as $semester) {
                    $alreadyExists = $existingLegers->contains(
                        fn (NilaiLegerSiswa $l) => $l->tahun_ajaran === $tahunAjaran && $l->semester === $semester
                    );

                    if ($alreadyExists) {
                        continue;
                    }

                    $nilaiJson = [];
                    foreach ($mapelKeyMap as $jsonKey) {
                        $baseScore = isset($referenceJson[$jsonKey]) ? (int) $referenceJson[$jsonKey] : null;
                        $nilaiJson[$jsonKey] = $baseScore !== null
                            ? max(70, min(98, $baseScore + random_int(-4, 4)))
                            : random_int(75, 96);
                    }

                    $rata6 = round(collect($enamMapelKeys)->avg(fn (string $k) => $nilaiJson[$k]), 2);
                    $rataAll = round(collect($nilaiJson)->avg(), 2);

                    $leger = NilaiLegerSiswa::create([
                        'id' => (string) Str::uuid(),
                        'siswa_id' => $siswa->id,
                        'tahun_ajaran' => $tahunAjaran,
                        'semester' => $semester,
                        'rata_6_mapel' => $rata6,
                        'rata_keseluruhan' => $rataAll,
                        'nilai_json' => $nilaiJson,
                    ]);
                    $createdLegers++;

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
                        $createdDetails++;
                    }
                }
            }
        });

        $this->command?->info("Berhasil melengkapi {$createdLegers} nilai leger semester dan {$createdDetails} detail nilai siswa.");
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
