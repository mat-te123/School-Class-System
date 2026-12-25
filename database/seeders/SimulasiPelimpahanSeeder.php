<?php

namespace Database\Seeders;

use App\Models\DetailPendaftaranPilihan;
use App\Models\PaketMenuPilihan;
use App\Models\PendaftaranPilihan;
use App\Models\PeriodePendaftaran;
use App\Services\PenjurusanPlacementService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SimulasiPelimpahanSeeder extends Seeder
{
    /**
     * Mengatur skenario persaingan kuota pada periode aktif agar mekanisme
     * Pelimpahan Kompetensi terpicu saat kalkulasi penjurusan dijalankan.
     */
    public function run(): void
    {
        $periodeAktif = PeriodePendaftaran::where('is_active', true)->first();

        if (! $periodeAktif) {
            $this->command?->warn('Tidak ada periode pendaftaran yang aktif.');

            return;
        }

        if ($periodeAktif->is_hasil_final) {
            $this->command?->warn("Periode '{$periodeAktif->nama_periode}' sudah difinalisasi. Buka finalisasi terlebih dahulu.");

            return;
        }

        $pakets = PaketMenuPilihan::where('periode_id', $periodeAktif->id)
            ->where('is_active', true)
            ->orderBy('nama_menu')
            ->get()
            ->values();

        if ($pakets->count() < 5) {
            $this->command?->warn('Minimal diperlukan 5 paket menu aktif untuk skenario pelimpahan.');

            return;
        }

        $pendaftaranList = PendaftaranPilihan::where('periode_pendaftaran_id', $periodeAktif->id)
            ->orderBy('tanggal_submit')
            ->get();

        if ($pendaftaranList->count() < 50) {
            $this->command?->warn("Minimal diperlukan 50 pendaftaran siswa (saat ini: {$pendaftaranList->count()}).");

            return;
        }

        // Paket favorit (Menu 1, 4, 5) diberi kuota lebih kecil (total 45 kursi),
        // sedangkan Menu 2 & 3 diberi kuota lebih besar (masing-masing 20 kursi) untuk menampung pelimpahan.
        $kuotaMap = [
            $pakets[0]->id => 15, // Menu 1 (P1)
            $pakets[1]->id => 20, // Menu 2 (P2)
            $pakets[2]->id => 20, // Menu 3 (P3)
            $pakets[3]->id => 15, // Menu 4 (P4)
            $pakets[4]->id => 15, // Menu 5 (P5)
        ];

        $paketFavoritIds = [$pakets[0]->id, $pakets[3]->id, $pakets[4]->id];
        $paketAlternatifIds = [$pakets[1]->id, $pakets[2]->id, $pakets[0]->id];

        DB::transaction(function () use ($pakets, $kuotaMap, $pendaftaranList, $paketFavoritIds, $paketAlternatifIds) {
            foreach ($pakets as $paket) {
                $paket->update([
                    'kuota_kapasitas' => $kuotaMap[$paket->id],
                    'kuota_terisi' => 0,
                ]);
            }

            $total = $pendaftaranList->count();
            $batasFavorit = (int) round($total * 0.78); // ~56 dari 72 siswa memilih 3 paket favorit yang total kuotanya 45

            foreach ($pendaftaranList as $index => $pendaftaran) {
                DetailPendaftaranPilihan::where('pendaftaran_pilihan_id', $pendaftaran->id)->delete();

                $pilihanIds = $index < $batasFavorit
                    ? collect($paketFavoritIds)->shuffle()->values()->all()
                    : collect($paketAlternatifIds)->shuffle()->values()->all();

                foreach ($pilihanIds as $urutan => $paketId) {
                    DetailPendaftaranPilihan::create([
                        'id' => (string) Str::uuid(),
                        'pendaftaran_pilihan_id' => $pendaftaran->id,
                        'paket_menu_pilihan_id' => $paketId,
                        'urutan_pilihan' => $urutan + 1,
                    ]);

                    PaketMenuPilihan::where('id', $paketId)->increment('kuota_terisi');
                }
            }
        });

        $result = app(PenjurusanPlacementService::class)->calculatePlacement($periodeAktif->id, [
            'aktifkan_pelimpahan' => true,
        ]);

        $this->command?->info("Simulasi Pelimpahan Kompetensi selesai untuk periode '{$periodeAktif->nama_periode}':");
        $this->command?->line(' - Diproses: '.($result['processed'] ?? 0));
        $this->command?->line(' - Ditempatkan reguler: '.($result['placed_reguler'] ?? 0));
        $this->command?->line(' - Pelimpahan Kompetensi: '.($result['placed_pelimpahan'] ?? 0));
        $this->command?->line(' - Perlu Verifikasi: '.($result['perlu_verifikasi'] ?? 0));
        $this->command?->line(' - Kuota Penuh: '.($result['kuota_penuh'] ?? 0));
    }
}
