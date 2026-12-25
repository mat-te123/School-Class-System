<?php

namespace Database\Seeders;

use App\Models\PeriodePendaftaran;
use App\Services\PenjurusanPlacementService;
use Illuminate\Database\Seeder;

class SimulasiHasilSeleksiSeeder extends Seeder
{
    /**
     * Menjalankan kalkulasi penjurusan pada periode aktif agar tabel hasil_seleksi terisi
     * dan tombol Finalisasi Hasil Seleksi menjadi aktif.
     */
    public function run(): void
    {
        $periodeAktif = PeriodePendaftaran::where('is_active', true)->first();

        if (! $periodeAktif) {
            $this->command?->warn('Tidak ada periode pendaftaran yang aktif.');

            return;
        }

        if ($periodeAktif->is_hasil_final) {
            $this->command?->warn("Periode '{$periodeAktif->nama_periode}' sudah difinalisasi (is_hasil_final = true).");

            return;
        }

        $result = app(PenjurusanPlacementService::class)->calculatePlacement($periodeAktif->id, [
            'aktifkan_pelimpahan' => true,
        ]);

        $this->command?->info("Hasil seleksi berhasil di-seed untuk periode '{$periodeAktif->nama_periode}':");
        $this->command?->line(' - Diproses: '.($result['processed'] ?? 0));
        $this->command?->line(' - Ditempatkan reguler: '.($result['placed_reguler'] ?? 0));
        $this->command?->line(' - Pelimpahan Kompetensi: '.($result['placed_pelimpahan'] ?? 0));
        $this->command?->line(' - Perlu Verifikasi: '.($result['perlu_verifikasi'] ?? 0));
        $this->command?->line(' - Kuota Penuh: '.($result['kuota_penuh'] ?? 0));
    }
}
