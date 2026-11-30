<?php

namespace App\Services;

use App\Models\HasilSeleksi;
use App\Models\KriteriaBobotMenu;
use App\Models\MasterMataPelajaran;
use App\Models\NilaiLegerSiswa;
use App\Models\PaketMenuPilihan;
use App\Models\PendaftaranPilihan;
use App\Models\PeriodePendaftaran;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PenjurusanPlacementService
{
    /**
     * Calculate placement for all students in the given period.
     * Returns array with placement statistics.
     */
    public function calculatePlacement(string $periodeId): array
    {
        $periode = PeriodePendaftaran::findOrFail($periodeId);

        // Process every submitted registration; admin approval is not part of placement eligibility.
        $pendaftaranList = PendaftaranPilihan::with(['detailPendaftaran.paketMenuPilihan', 'siswa'])
            ->where('periode_pendaftaran_id', $periodeId)
            ->get();

        if ($pendaftaranList->isEmpty()) {
            return [
                'success' => true,
                'message' => 'Tidak ada pendaftaran untuk diproses.',
                'processed' => 0,
            ];
        }

        // Get all nilai leger for students
        $siswaIds = $pendaftaranList->pluck('siswa_id')->unique();
        $nilaiLeger = NilaiLegerSiswa::whereIn('siswa_id', $siswaIds)
            ->get()
            ->keyBy('siswa_id');

        // Get all kriteria bobot for all paket menu
        $paketIds = $pendaftaranList->flatMap(fn ($p) => $p->detailPendaftaran->pluck('paket_menu_pilihan_id'))->unique();
        $kriteriaBobot = KriteriaBobotMenu::with('mataPelajaran')
            ->whereIn('paket_menu_pilihan_id', $paketIds)
            ->get()
            ->groupBy('paket_menu_pilihan_id');

        // Track kuota per paket (inisialisasi terisi = 0 untuk penempatan periode ini)
        $paketModels = PaketMenuPilihan::whereIn('id', $paketIds)->get();
        $paketNames = $paketModels->pluck('nama_menu', 'id')->toArray();
        $defaultConfig = $periode->resolvedTiebreakerConfig();
        $paketTiebreakerConfigs = $paketModels->mapWithKeys(fn ($p) => [
            $p->id => $p->resolvedTiebreakerConfig($periode),
        ])->all();
        $kuota = $paketModels->mapWithKeys(fn ($p) => [
            $p->id => [
                'kapasitas' => (int) $p->kuota_kapasitas,
                'terisi' => 0,
            ],
        ])
            ->all();

        $studentLogs = [];

        // Calculate scores for each student for each of their choices, grouped by urutan_pilihan
        $choicesByRound = [];
        $maxRound = (int) ($periode->max_pilihan_siswa ?? 3);
        $mapelNamesById = MasterMataPelajaran::pluck('nama_mapel', 'id')->toArray();
        $tiebreakerMapels = MasterMataPelajaran::where('is_tiebreaker_default', true)->pluck('nama_mapel')->toArray();

        foreach ($pendaftaranList as $pendaftaran) {
            $siswaId = $pendaftaran->siswa_id;
            $leger = $nilaiLeger->get($siswaId);

            $tiebreakerScore = 0;
            $nilaiJson = $leger->nilai_json ?? [];
            foreach ($tiebreakerMapels as $mapel) {
                $tiebreakerScore += (float) ($nilaiJson[$mapel] ?? 0);
            }
            $rata6Mapel = (float) ($leger?->rata_6_mapel ?? 0);

            foreach ($pendaftaran->detailPendaftaran as $detail) {
                $paketId = $detail->paket_menu_pilihan_id;
                $skor = $this->calculateScore($leger, $kriteriaBobot->get($paketId, collect()));
                $round = (int) $detail->urutan_pilihan;
                $cfg = $paketTiebreakerConfigs[$paketId] ?? $defaultConfig;
                $weightedTiebreakerScore = $cfg['mode'] === 'weighted'
                    ? $this->calculateWeightedTiebreakerScore($nilaiJson, $tiebreakerScore, count($tiebreakerMapels), $rata6Mapel, $cfg['items'], $mapelNamesById)
                    : $tiebreakerScore;

                $choicesByRound[$round][] = [
                    'siswa_id' => $siswaId,
                    'paket_id' => $paketId,
                    'urutan_pilihan' => $round,
                    'skor_penempatan' => $skor,
                    'tiebreaker_score' => $tiebreakerScore,
                    'weighted_tiebreaker_score' => $weightedTiebreakerScore,
                    'rata_6_mapel' => $rata6Mapel,
                    'nilai_json' => $nilaiJson,
                    'tanggal_submit' => $pendaftaran->tanggal_submit,
                ];
            }
        }

        // Place students in tiered rounds (Pilihan 1 -> Pilihan 2 -> Pilihan 3)
        $resultsBySiswa = [];
        $placedStudents = [];
        $rankPerPaket = [];

        for ($round = 1; $round <= $maxRound; $round++) {
            if (empty($choicesByRound[$round])) {
                continue;
            }

            // Ambil kandidat pilihan round ini yang belum diterima di round sebelumnya
            $roundCandidates = array_values(array_filter(
                $choicesByRound[$round],
                fn ($c) => ! isset($placedStudents[$c['siswa_id']])
            ));

            // Kelompokkan dan urutkan kandidat per paket menggunakan aturan tiebreaker masing-masing kelas
            $candidatesByPaket = [];
            foreach ($roundCandidates as $c) {
                $candidatesByPaket[$c['paket_id']][] = $c;
            }

            $sortedRoundCandidates = [];
            foreach ($candidatesByPaket as $paketId => $group) {
                $cfg = $paketTiebreakerConfigs[$paketId] ?? $defaultConfig;
                usort($group, fn ($a, $b) => $this->compareCandidates($a, $b, $cfg['mode'], $cfg['items'], $mapelNamesById));
                foreach ($group as $item) {
                    $sortedRoundCandidates[] = $item;
                }
            }
            $roundCandidates = $sortedRoundCandidates;

            // Alokasikan siswa pada round ini ke kuota paket yang masih tersedia
            $placedInRoundByPaket = [];
            $displacedInRoundByPaket = [];

            foreach ($roundCandidates as $candidate) {
                $siswaId = $candidate['siswa_id'];
                $paketId = $candidate['paket_id'];
                $namaPaket = $paketNames[$paketId] ?? 'Paket';

                if (! isset($studentLogs[$siswaId])) {
                    $studentLogs[$siswaId] = [];
                }

                if (isset($placedStudents[$siswaId])) {
                    continue;
                }

                $kuotaData = $kuota[$paketId] ?? null;

                if (! $kuotaData) {
                    continue;
                }

                // Check if quota available
                if ($kuotaData['terisi'] < $kuotaData['kapasitas']) {
                    $rankPerPaket[$paketId] = ($rankPerPaket[$paketId] ?? 0) + 1;
                    $rank = $rankPerPaket[$paketId];

                    $studentLogs[$siswaId][] = "Evaluasi Pilihan {$candidate['urutan_pilihan']} ({$namaPaket}): Skor Utama {$candidate['skor_penempatan']}. Berhasil menempati peringkat {$rank} dari kuota {$kuotaData['kapasitas']}. Status: DITERIMA.";

                    $resultsBySiswa[$siswaId] = [
                        'siswa_id' => $siswaId,
                        'paket_menu_pilihan_id' => $paketId,
                        'pilihan_ke_diterima' => $candidate['urutan_pilihan'],
                        'rank_pada_pilihan' => $rank,
                        'skor_penempatan' => $candidate['skor_penempatan'],
                        'rata_6_mapel' => $candidate['rata_6_mapel'],
                        'mekanisme' => "Pilihan {$candidate['urutan_pilihan']}",
                        'is_tie_case' => false,
                        'tiebreaker_reason' => null,
                        'riwayat_proses' => json_encode($studentLogs[$siswaId]),
                    ];

                    $placedStudents[$siswaId] = true;
                    $kuota[$paketId]['terisi']++;
                    $placedInRoundByPaket[$paketId][] = $candidate;
                } else {
                    $studentLogs[$siswaId][] = "Evaluasi Pilihan {$candidate['urutan_pilihan']} ({$namaPaket}): Skor Utama {$candidate['skor_penempatan']}. Kuota maksimal {$kuotaData['kapasitas']} telah terisi penuh oleh pendaftar dengan kriteria lebih tinggi. Status: TERGESER.";
                    $displacedInRoundByPaket[$paketId][] = $candidate;
                }
            }

            // Tandai kandidat yang terlibat nilai sama di batas kuota (cut-off) pada round ini
            foreach ($displacedInRoundByPaket as $paketId => $displacedList) {
                $placedList = $placedInRoundByPaket[$paketId] ?? [];
                if (empty($placedList)) {
                    continue;
                }

                $cutoffScore = end($placedList)['skor_penempatan'];
                $displacedAtCutoff = array_filter($displacedList, fn ($c) => $c['skor_penempatan'] === $cutoffScore);
                if (empty($displacedAtCutoff)) {
                    continue;
                }

                $cfg = $paketTiebreakerConfigs[$paketId] ?? $defaultConfig;
                $sampleLoser = reset($displacedAtCutoff);
                foreach ($placedList as $winner) {
                    if ($winner['skor_penempatan'] === $cutoffScore && isset($resultsBySiswa[$winner['siswa_id']])) {
                        $reason = $this->describeTieResolution($winner, $sampleLoser, $cfg['mode'], $cfg['items'], $mapelNamesById, true);
                        $resultsBySiswa[$winner['siswa_id']]['is_tie_case'] = true;
                        $resultsBySiswa[$winner['siswa_id']]['tiebreaker_reason'] = $reason;
                    }
                }
            }
        }

        // Handle unplaced students (Kuota Penuh or Pelimpahan Kompetensi)
        foreach ($pendaftaranList as $pendaftaran) {
            $siswaId = $pendaftaran->siswa_id;
            if (! isset($placedStudents[$siswaId])) {
                $leger = $nilaiLeger->get($siswaId);
                $firstChoice = $pendaftaran->detailPendaftaran->first();
                $studentLogs[$siswaId][] = 'Siswa tidak berhasil lolos di semua pilihan prioritas. Status: TERLEMPAR / KUOTA PENUH.';

                if ($firstChoice) {
                    $resultsBySiswa[$siswaId] = [
                        'siswa_id' => $siswaId,
                        'paket_menu_pilihan_id' => null,
                        'pilihan_ke_diterima' => null,
                        'rank_pada_pilihan' => null,
                        'skor_penempatan' => $this->calculateScore($leger, $kriteriaBobot->get($firstChoice->paket_menu_pilihan_id, collect())),
                        'rata_6_mapel' => $leger?->rata_6_mapel ?? 0,
                        'mekanisme' => 'Kuota Penuh',
                        'is_tie_case' => false,
                        'tiebreaker_reason' => null,
                        'riwayat_proses' => json_encode($studentLogs[$siswaId] ?? []),
                    ];
                }
            }
        }

        $results = array_values($resultsBySiswa);

        // Save to database
        $now = now();
        DB::transaction(function () use ($results, $now, $periodeId) {
            HasilSeleksi::where('periode_pendaftaran_id', $periodeId)->delete();

            // Insert new results
            foreach ($results as $result) {
                HasilSeleksi::create([
                    'id' => (string) Str::uuid(),
                    'periode_pendaftaran_id' => $periodeId,
                    ...$result,
                    'tanggal_diproses' => $now,
                    'is_manual_override' => false,
                ]);
            }
        });

        return [
            'success' => true,
            'message' => 'Proses penempatan berhasil dijalankan.',
            'processed' => count($results),
            'placed' => count($placedStudents),
            'unplaced' => count($results) - count($placedStudents),
        ];
    }

    /**
     * Calculate placement score based on kriteria bobot.
     */
    private function calculateScore(?NilaiLegerSiswa $leger, $kriteriaBobot): float
    {
        if (! $leger || $kriteriaBobot->isEmpty()) {
            return 0;
        }

        $nilaiJson = $leger->nilai_json ?? [];
        $totalScore = 0;
        $totalBobot = 0;

        foreach ($kriteriaBobot as $kb) {
            $mapelNama = $kb->mataPelajaran?->nama_mapel;
            $nilai = $nilaiJson[$mapelNama] ?? 0;
            $bobot = $kb->bobot_persen ?? 0;

            $totalScore += ($nilai * $bobot / 100);
            $totalBobot += $bobot;
        }

        // Normalize if total bobot != 100
        if ($totalBobot > 0 && $totalBobot != 100) {
            $totalScore = ($totalScore / $totalBobot) * 100;
        }

        return round($totalScore, 2);
    }

    /**
     * Menghitung skor gabungan tiebreaker berdasarkan bobot (%) tiap kriteria.
     */
    private function calculateWeightedTiebreakerScore(
        array $nilaiJson,
        float $tiebreakerDefaultSum,
        int $tiebreakerDefaultCount,
        float $rata6Mapel,
        array $rules,
        array $mapelNamesById
    ): float {
        $totalScore = 0.0;
        $totalBobot = 0.0;

        foreach ($rules as $rule) {
            $bobot = (float) ($rule['bobot'] ?? 0);
            if ($bobot <= 0) {
                continue;
            }

            $type = $rule['type'] ?? '';
            $nilai = 0.0;

            if ($type === 'mapel' && ! empty($rule['mapel_id'])) {
                $mapelName = $mapelNamesById[$rule['mapel_id']] ?? null;
                $nilai = $mapelName ? (float) ($nilaiJson[$mapelName] ?? 0) : 0.0;
            } elseif ($type === 'tiebreaker_default') {
                $nilai = $tiebreakerDefaultCount > 0 ? ($tiebreakerDefaultSum / $tiebreakerDefaultCount) : 0.0;
            } elseif ($type === 'rata_6_mapel') {
                $nilai = $rata6Mapel;
            } else {
                continue;
            }

            $totalScore += ($nilai * $bobot / 100);
            $totalBobot += $bobot;
        }

        if ($totalBobot > 0 && $totalBobot != 100.0) {
            $totalScore = ($totalScore / $totalBobot) * 100;
        }

        return round($totalScore, 2);
    }

    /**
     * Membandingkan dua kandidat sesuai mode & urutan aturan tiebreaker periode.
     */
    private function compareCandidates(array $a, array $b, string $mode, array $rules, array $mapelNamesById): int
    {
        if ($a['skor_penempatan'] !== $b['skor_penempatan']) {
            return $b['skor_penempatan'] <=> $a['skor_penempatan'];
        }

        if ($mode === 'weighted') {
            if ($a['weighted_tiebreaker_score'] !== $b['weighted_tiebreaker_score']) {
                return $b['weighted_tiebreaker_score'] <=> $a['weighted_tiebreaker_score'];
            }
            if ($a['rata_6_mapel'] !== $b['rata_6_mapel']) {
                return $b['rata_6_mapel'] <=> $a['rata_6_mapel'];
            }
            if ($a['tanggal_submit'] != $b['tanggal_submit']) {
                return $a['tanggal_submit'] <=> $b['tanggal_submit'];
            }

            return $a['siswa_id'] <=> $b['siswa_id'];
        }

        foreach ($rules as $rule) {
            $type = $rule['type'] ?? '';
            if ($type === 'mapel' && ! empty($rule['mapel_id'])) {
                $mapelName = $mapelNamesById[$rule['mapel_id']] ?? null;
                if ($mapelName) {
                    $valA = (float) ($a['nilai_json'][$mapelName] ?? 0);
                    $valB = (float) ($b['nilai_json'][$mapelName] ?? 0);
                    if ($valA !== $valB) {
                        return $valB <=> $valA;
                    }
                }
            } elseif ($type === 'tiebreaker_default') {
                if ($a['tiebreaker_score'] !== $b['tiebreaker_score']) {
                    return $b['tiebreaker_score'] <=> $a['tiebreaker_score'];
                }
            } elseif ($type === 'rata_6_mapel') {
                if ($a['rata_6_mapel'] !== $b['rata_6_mapel']) {
                    return $b['rata_6_mapel'] <=> $a['rata_6_mapel'];
                }
            } elseif ($type === 'tanggal_submit') {
                if ($a['tanggal_submit'] != $b['tanggal_submit']) {
                    return $a['tanggal_submit'] <=> $b['tanggal_submit'];
                }
            }
        }

        return $a['siswa_id'] <=> $b['siswa_id'];
    }

    /**
     * Menghasilkan penjelasan singkat kriteria yang memecah nilai sama.
     */
    private function describeTieResolution(array $winner, array $loser, string $mode, array $rules, array $mapelNamesById, bool $isWinner): string
    {
        if ($mode === 'weighted' && $winner['weighted_tiebreaker_score'] !== $loser['weighted_tiebreaker_score']) {
            return ($isWinner ? 'Unggul' : 'Kalah')." pada skor bobot tiebreaker ({$winner['weighted_tiebreaker_score']} vs {$loser['weighted_tiebreaker_score']})";
        }

        foreach ($rules as $rule) {
            $type = $rule['type'] ?? '';
            if ($type === 'mapel' && ! empty($rule['mapel_id'])) {
                $mapelName = $mapelNamesById[$rule['mapel_id']] ?? null;
                if ($mapelName) {
                    $valW = (float) ($winner['nilai_json'][$mapelName] ?? 0);
                    $valL = (float) ($loser['nilai_json'][$mapelName] ?? 0);
                    if ($valW !== $valL) {
                        return ($isWinner ? 'Unggul' : 'Kalah')." pada mapel {$mapelName} ({$valW} vs {$valL})";
                    }
                }
            } elseif ($type === 'tiebreaker_default' && $winner['tiebreaker_score'] !== $loser['tiebreaker_score']) {
                return ($isWinner ? 'Unggul' : 'Kalah')." pada skor mapel tiebreaker ({$winner['tiebreaker_score']} vs {$loser['tiebreaker_score']})";
            } elseif ($type === 'rata_6_mapel' && $winner['rata_6_mapel'] !== $loser['rata_6_mapel']) {
                return ($isWinner ? 'Unggul' : 'Kalah')." pada rata-rata 6 mapel ({$winner['rata_6_mapel']} vs {$loser['rata_6_mapel']})";
            } elseif ($type === 'tanggal_submit' && $winner['tanggal_submit'] != $loser['tanggal_submit']) {
                return $isWinner ? 'Waktu submit pendaftaran lebih awal' : 'Waktu submit pendaftaran lebih akhir';
            }
        }

        return 'Diselesaikan secara deterministik oleh sistem';
    }

    /**
     * Mengambil daftar kasus nilai sama (tie) di batas kuota per paket kelas pada periode tertentu.
     */
    public function getTieCases(string $periodeId): array
    {
        $periode = PeriodePendaftaran::findOrFail($periodeId);
        $pakets = PaketMenuPilihan::where('periode_id', $periodeId)
            ->where('is_active', true)
            ->orderBy('nama_menu')
            ->get();

        if ($pakets->isEmpty()) {
            return [];
        }

        $pendaftaranList = PendaftaranPilihan::with(['detailPendaftaran', 'siswa'])
            ->where('periode_pendaftaran_id', $periodeId)
            ->get();

        if ($pendaftaranList->isEmpty()) {
            return [];
        }

        $siswaIds = $pendaftaranList->pluck('siswa_id')->unique();
        $nilaiLeger = NilaiLegerSiswa::whereIn('siswa_id', $siswaIds)->get()->keyBy('siswa_id');
        $hasilBySiswa = HasilSeleksi::with('paketMenuPilihan')
            ->where('periode_pendaftaran_id', $periodeId)
            ->get()
            ->keyBy('siswa_id');

        $kriteriaBobot = KriteriaBobotMenu::with('mataPelajaran')
            ->whereIn('paket_menu_pilihan_id', $pakets->pluck('id'))
            ->get()
            ->groupBy('paket_menu_pilihan_id');

        $mapelNamesById = MasterMataPelajaran::pluck('nama_mapel', 'id')->toArray();
        $tiebreakerMapels = MasterMataPelajaran::where('is_tiebreaker_default', true)->pluck('nama_mapel')->toArray();

        $tieCases = [];

        foreach ($pakets as $paket) {
            $cfg = $paket->resolvedTiebreakerConfig($periode);
            $tiebreakerMode = $cfg['mode'];
            $rules = $cfg['items'];
            $placedInPaket = $hasilBySiswa->filter(fn ($h) => $h->paket_menu_pilihan_id === $paket->id);
            if ($placedInPaket->isEmpty()) {
                continue;
            }

            $cutoffScore = $placedInPaket->min('skor_penempatan');
            $candidates = [];

            foreach ($pendaftaranList as $pendaftaran) {
                $detail = $pendaftaran->detailPendaftaran->firstWhere('paket_menu_pilihan_id', $paket->id);
                if (! $detail) {
                    continue;
                }

                $leger = $nilaiLeger->get($pendaftaran->siswa_id);
                $skor = $this->calculateScore($leger, $kriteriaBobot->get($paket->id, collect()));
                if ($skor !== (float) $cutoffScore) {
                    continue;
                }

                $hasil = $hasilBySiswa->get($pendaftaran->siswa_id);
                $isPlacedHere = $hasil && $hasil->paket_menu_pilihan_id === $paket->id;

                // Hanya sertakan siswa yang lolos ke paket ini atau yang benar-benar tergeser (tidak lolos di pilihan lebih tinggi)
                $lostHere = ! $hasil
                    || $hasil->paket_menu_pilihan_id === null
                    || ($hasil->pilihan_ke_diterima !== null && $hasil->pilihan_ke_diterima > $detail->urutan_pilihan);

                if (! $isPlacedHere && ! $lostHere) {
                    continue;
                }

                $nilaiJson = $leger?->nilai_json ?? [];
                $tiebreakerScore = 0;
                foreach ($tiebreakerMapels as $m) {
                    $tiebreakerScore += (float) ($nilaiJson[$m] ?? 0);
                }
                $rata6Mapel = (float) ($leger?->rata_6_mapel ?? 0);
                $displayTiebreakerScore = $tiebreakerMode === 'weighted'
                    ? $this->calculateWeightedTiebreakerScore($nilaiJson, $tiebreakerScore, count($tiebreakerMapels), $rata6Mapel, $rules, $mapelNamesById)
                    : $tiebreakerScore;

                $candidates[] = [
                    'siswa_id' => $pendaftaran->siswa_id,
                    'hasil_id' => $hasil?->id,
                    'nama_lengkap' => $pendaftaran->siswa?->nama_lengkap ?? '-',
                    'nisn' => $pendaftaran->siswa?->nisn ?? '-',
                    'urutan_pilihan' => $detail->urutan_pilihan,
                    'skor_penempatan' => $skor,
                    'tiebreaker_score' => $displayTiebreakerScore,
                    'rata_6_mapel' => $rata6Mapel,
                    'tanggal_submit' => $pendaftaran->tanggal_submit?->format('d/m/Y H:i:s') ?? '-',
                    'nilai_json' => $nilaiJson,
                    'status_saat_ini' => $isPlacedHere ? 'lolos' : 'tergeser',
                    'rank_pada_pilihan' => $isPlacedHere ? $hasil->rank_pada_pilihan : null,
                    'paket_diterima_saat_ini' => $hasil?->paketMenuPilihan?->nama_menu ?? 'Belum Ditempatkan',
                    'is_manual_override' => (bool) ($hasil?->is_manual_override ?? false),
                    'tiebreaker_reason' => $hasil?->tiebreaker_reason,
                ];
            }

            $placedCount = collect($candidates)->where('status_saat_ini', 'lolos')->count();
            $displacedCount = collect($candidates)->where('status_saat_ini', 'tergeser')->count();

            if ($placedCount > 0 && $displacedCount > 0) {
                usort($candidates, function ($a, $b) {
                    if ($a['status_saat_ini'] !== $b['status_saat_ini']) {
                        return $a['status_saat_ini'] === 'lolos' ? -1 : 1;
                    }

                    return ($a['rank_pada_pilihan'] ?? 9999) <=> ($b['rank_pada_pilihan'] ?? 9999);
                });

                $tieCases[] = [
                    'paket_id' => $paket->id,
                    'nama_menu' => $paket->nama_menu,
                    'rumpun' => $paket->rumpun,
                    'kuota_kapasitas' => (int) $paket->kuota_kapasitas,
                    'terisi' => $placedInPaket->count(),
                    'cutoff_score' => (float) $cutoffScore,
                    'slots_contested' => $placedCount,
                    'candidates' => $candidates,
                ];
            }
        }

        return $tieCases;
    }

    /**
     * Resolusi manual kasus nilai sama: menukar slot batas kuota antara pemenang baru dan penghuni slot saat ini.
     */
    public function resolveTieCase(
        string $periodeId,
        string $paketId,
        string $winnerSiswaId,
        string $loserSiswaId,
        ?string $adminId,
        string $catatan
    ): void {
        DB::transaction(function () use ($periodeId, $paketId, $winnerSiswaId, $loserSiswaId, $adminId, $catatan) {
            $hasilWinner = HasilSeleksi::where('periode_pendaftaran_id', $periodeId)
                ->where('siswa_id', $winnerSiswaId)
                ->firstOrFail();

            $hasilLoser = HasilSeleksi::where('periode_pendaftaran_id', $periodeId)
                ->where('siswa_id', $loserSiswaId)
                ->where('paket_menu_pilihan_id', $paketId)
                ->firstOrFail();

            $targetRank = $hasilLoser->rank_pada_pilihan;
            $winnerChoiceOrder = PendaftaranPilihan::where('periode_pendaftaran_id', $periodeId)
                ->where('siswa_id', $winnerSiswaId)
                ->first()
                ?->detailPendaftaran()
                ->where('paket_menu_pilihan_id', $paketId)
                ->value('urutan_pilihan');

            $hasilLoser->update([
                'paket_menu_pilihan_id' => null,
                'pilihan_ke_diterima' => null,
                'rank_pada_pilihan' => null,
                'mekanisme' => 'Kuota Penuh',
                'is_manual_override' => true,
                'is_tie_case' => true,
                'tiebreaker_reason' => "Tergeser via resolusi manual admin: {$catatan}",
                'catatan_perubahan' => $catatan,
                'diubah_oleh' => $adminId,
                'tanggal_perubahan' => now(),
            ]);

            $hasilWinner->update([
                'paket_menu_pilihan_id' => $paketId,
                'pilihan_ke_diterima' => $winnerChoiceOrder ?? $hasilWinner->pilihan_ke_diterima,
                'rank_pada_pilihan' => $targetRank,
                'mekanisme' => 'Pelimpahan Kompetensi',
                'is_manual_override' => true,
                'is_tie_case' => true,
                'tiebreaker_reason' => "Menang via resolusi manual admin: {$catatan}",
                'catatan_perubahan' => $catatan,
                'diubah_oleh' => $adminId,
                'tanggal_perubahan' => now(),
            ]);
        });
    }
}
