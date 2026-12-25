<?php

namespace Database\Seeders;

use App\Models\DetailPendaftaranPilihan;
use App\Models\PaketMenuPilihan;
use App\Models\PendaftaranPilihan;
use App\Models\PeriodePendaftaran;
use App\Models\Siswa;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SimulasiPilihanSiswaSeeder extends Seeder
{
    /**
     * Simulasi pengisian pilihan daftar kelas (paket menu) oleh siswa pada periode aktif.
     */
    public function run(): void
    {
        $periodeAktif = PeriodePendaftaran::where('is_active', true)->first();

        if (! $periodeAktif) {
            $this->command?->warn('Tidak ada periode pendaftaran yang aktif.');

            return;
        }

        $maxPilihan = (int) ($periodeAktif->max_pilihan_siswa ?? 3);

        $paketAktif = PaketMenuPilihan::where('periode_id', $periodeAktif->id)
            ->where('is_active', true)
            ->orderBy('nama_menu')
            ->get();

        if ($paketAktif->count() < $maxPilihan) {
            $this->command?->warn("Jumlah paket aktif ({$paketAktif->count()}) kurang dari batas pilihan ({$maxPilihan}).");

            return;
        }

        $sudahMemilihIds = PendaftaranPilihan::where('periode_pendaftaran_id', $periodeAktif->id)
            ->pluck('siswa_id');

        $siswaList = Siswa::where('is_active', true)
            ->whereNotIn('id', $sudahMemilihIds)
            ->orderBy('nisn')
            ->get();

        if ($siswaList->isEmpty()) {
            $this->command?->info('Semua siswa aktif sudah memiliki pilihan pada periode ini.');

            return;
        }

        $totalSiswa = $siswaList->count();
        $rekapPilihan1 = [];

        DB::transaction(function () use ($siswaList, $paketAktif, $periodeAktif, $maxPilihan, $totalSiswa, &$rekapPilihan1) {
            foreach ($siswaList as $index => $siswa) {
                $pilihanPaket = $paketAktif->shuffle()->take($maxPilihan)->values();
                $submitTime = now()->subMinutes($totalSiswa - $index);

                $pendaftaran = PendaftaranPilihan::create([
                    'id' => (string) Str::uuid(),
                    'siswa_id' => $siswa->id,
                    'periode_pendaftaran_id' => $periodeAktif->id,
                    'tanggal_submit' => $submitTime,
                ]);

                foreach ($pilihanPaket as $urutan => $paket) {
                    DetailPendaftaranPilihan::create([
                        'id' => (string) Str::uuid(),
                        'pendaftaran_pilihan_id' => $pendaftaran->id,
                        'paket_menu_pilihan_id' => $paket->id,
                        'urutan_pilihan' => $urutan + 1,
                    ]);

                    PaketMenuPilihan::where('id', $paket->id)->increment('kuota_terisi');

                    if ($urutan === 0) {
                        $rekapPilihan1[$paket->nama_menu] = ($rekapPilihan1[$paket->nama_menu] ?? 0) + 1;
                    }
                }
            }
        });

        ksort($rekapPilihan1);
        $this->command?->info("Simulasi selesai: {$totalSiswa} siswa memilih {$maxPilihan} paket kelas pada periode '{$periodeAktif->nama_periode}'.");
        foreach ($rekapPilihan1 as $namaMenu => $jumlah) {
            $this->command?->line(" - Pilihan 1 {$namaMenu}: {$jumlah} siswa");
        }
    }
}
