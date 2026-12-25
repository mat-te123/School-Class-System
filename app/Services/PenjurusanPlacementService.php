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
    private PelimpahanKompetensiService $pelimpahanService;

    public function __construct(?PelimpahanKompetensiService $pelimpahanService = null)
    {
        $this->pelimpahanService = $pelimpahanService ?? new PelimpahanKompetensiService;
    }

    /**
     * Calculate placement for all students in the given period.
     * Returns array with placement statistics.
     *
     * @param  array{
     *   aktifkan_pelimpahan?: bool,
     *   batas_minimum_skor?: float|null,
     *   pertahankan_manual?: bool,
     *   simulasi?: bool
     * }  $options
     */
    public function calculatePlacement(string $periodeId, array $options = []): array
    {
        $aktifkanPelimpahan = (bool) ($options['aktifkan_pelimpahan'] ?? true);
        $batasMinimumSkor = isset($options['batas_minimum_skor']) && $options['batas_minimum_skor'] !== null
            ? (float) $options['batas_minimum_skor']
            : null;
        $pertahankanManual = (bool) ($options['pertahankan_manual'] ?? true);
        $simulasi = (bool) ($options['simulasi'] ?? false);

        $periode = PeriodePendaftaran::findOrFail($periodeId);

        // Process every submitted registration; admin approval is not part of placement eligibility.
        $pendaftaranList = PendaftaranPilihan::with(['detailPendaftaran.paketMenuPilihan', 'siswa'])
            ->where('periode_pendaftaran_id', $periodeId)
            ->get();

        if ($pendaftaranList->isEmpty()) {
            return [
                'success' => true,
                'message' => 'Tidak ada pendaftaran untuk diproses.',
                'simulasi' => $simulasi,
                'processed' => 0,
                'placed' => 0,
                'placed_reguler' => 0,
                'placed_pelimpahan' => 0,
                'perlu_verifikasi' => 0,
                'kuota_penuh' => 0,
                'preserved_manual' => 0,
                'unplaced' => 0,
            ];
        }

        // Get averaged nilai leger (Ganjil + Genap) for students
        $siswaIds = $pendaftaranList->pluck('siswa_id')->unique();
        $nilaiLeger = $this->resolveAveragedLegers($siswaIds, $periode->tahun_ajaran);

        // Ambil seluruh paket aktif periode ini + paket yang pernah dipilih siswa
        $activePakets = PaketMenuPilihan::where('periode_id', $periodeId)
            ->where('is_active', true)
            ->orderBy('nama_menu')
            ->get();

        $chosenPaketIds = $pendaftaranList->flatMap(fn ($p) => $p->detailPendaftaran->pluck('paket_menu_pilihan_id'))->unique();
        $allPaketIds = $activePakets->pluck('id')->merge($chosenPaketIds)->unique();

        $paketModels = PaketMenuPilihan::whereIn('id', $allPaketIds)->get();
        $kriteriaBobot = KriteriaBobotMenu::with('mataPelajaran')
            ->whereIn('paket_menu_pilihan_id', $allPaketIds)
            ->get()
            ->groupBy('paket_menu_pilihan_id');

        $paketNames = $paketModels->pluck('nama_menu', 'id')->toArray();
        $kuota = $paketModels->mapWithKeys(fn ($p) => [
            $p->id => [
                'kapasitas' => (int) $p->kuota_kapasitas,
                'terisi' => 0,
            ],
        ])
            ->all();

        $resultsBySiswa = [];
        $placedStudents = [];
        $preservedManualSiswaIds = [];
        $rankPerPaket = [];

        if ($pertahankanManual) {
            $manualOverrides = HasilSeleksi::where('periode_pendaftaran_id', $periodeId)
                ->where('is_manual_override', true)
                ->get();

            foreach ($manualOverrides as $manual) {
                $placedStudents[$manual->siswa_id] = true;
                $preservedManualSiswaIds[$manual->siswa_id] = true;
                if ($manual->paket_menu_pilihan_id && isset($kuota[$manual->paket_menu_pilihan_id])) {
                    $kuota[$manual->paket_menu_pilihan_id]['terisi']++;
                    $rankPerPaket[$manual->paket_menu_pilihan_id] = max(
                        $rankPerPaket[$manual->paket_menu_pilihan_id] ?? 0,
                        (int) ($manual->rank_pada_pilihan ?? 0),
                        $kuota[$manual->paket_menu_pilihan_id]['terisi']
                    );
                }
            }
        }

        $studentLogs = [];

        // Calculate scores for each student for each of their choices, grouped by urutan_pilihan
        $choicesByRound = [];
        $maxRound = (int) ($periode->max_pilihan_siswa ?? 3);
        $mapelNamesById = MasterMataPelajaran::pluck('nama_mapel', 'id')->toArray();
        $defaultTiebreakerMapels = MasterMataPelajaran::where('is_tiebreaker_default', true)->pluck('nama_mapel')->toArray();
        $paketTiebreakerMapels = $paketModels->mapWithKeys(fn ($p) => [
            $p->id => $this->resolveTiebreakerMapelsForPaket($p, $defaultTiebreakerMapels, $mapelNamesById),
        ])->all();

        foreach ($pendaftaranList as $pendaftaran) {
            $siswaId = $pendaftaran->siswa_id;
            if (isset($preservedManualSiswaIds[$siswaId])) {
                continue;
            }

            $leger = $nilaiLeger->get($siswaId);

            $nilaiJson = $leger->nilai_json ?? [];
            $rata6Mapel = (float) ($leger?->rata_6_mapel ?? 0);

            foreach ($pendaftaran->detailPendaftaran as $detail) {
                $paketId = $detail->paket_menu_pilihan_id;
                $skor = $this->calculateScore($leger, $kriteriaBobot->get($paketId, collect()));
                $round = (int) $detail->urutan_pilihan;
                $tiebreakerScore = $this->calculatePriorityScore(
                    $nilaiJson,
                    $paketTiebreakerMapels[$paketId] ?? $defaultTiebreakerMapels
                );

                $choicesByRound[$round][] = [
                    'siswa_id' => $siswaId,
                    'paket_id' => $paketId,
                    'urutan_pilihan' => $round,
                    'skor_penempatan' => $skor,
                    'tiebreaker_score' => $tiebreakerScore,
                    'rata_6_mapel' => $rata6Mapel,
                    'nilai_json' => $nilaiJson,
                    'tanggal_submit' => $pendaftaran->tanggal_submit,
                ];
            }
        }

        // Place students in tiered rounds (Pilihan 1 -> Pilihan 2 -> Pilihan 3)

        for ($round = 1; $round <= $maxRound; $round++) {
            if (empty($choicesByRound[$round])) {
                continue;
            }

            // Ambil kandidat pilihan round ini yang belum diterima di round sebelumnya
            $roundCandidates = array_values(array_filter(
                $choicesByRound[$round],
                fn ($c) => ! isset($placedStudents[$c['siswa_id']])
            ));

            // Kelompokkan dan urutkan kandidat per paket menggunakan nilai prioritas tiebreaker
            $candidatesByPaket = [];
            foreach ($roundCandidates as $c) {
                $candidatesByPaket[$c['paket_id']][] = $c;
            }

            $sortedRoundCandidates = [];
            foreach ($candidatesByPaket as $group) {
                usort($group, fn ($a, $b) => $this->compareCandidates($a, $b));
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

                $sampleLoser = reset($displacedAtCutoff);
                foreach ($placedList as $winner) {
                    if ($winner['skor_penempatan'] === $cutoffScore && isset($resultsBySiswa[$winner['siswa_id']])) {
                        $reason = $this->describeTieResolution($winner, $sampleLoser, true);
                        $resultsBySiswa[$winner['siswa_id']]['is_tie_case'] = true;
                        $resultsBySiswa[$winner['siswa_id']]['tiebreaker_reason'] = $reason;
                    }
                }
            }
        }

        $placedRegulerCount = count($resultsBySiswa);
        $placedPelimpahanCount = 0;
        $perluVerifikasiCount = 0;
        $kuotaPenuhCount = 0;

        // Handle unplaced students (Pelimpahan Kompetensi, Perlu Verifikasi, or Kuota Penuh)
        $unplacedPendaftaran = $pendaftaranList
            ->filter(fn ($p) => ! isset($placedStudents[$p->siswa_id]))
            ->values();

        if ($unplacedPendaftaran->isNotEmpty()) {
            if ($aktifkanPelimpahan && $activePakets->isNotEmpty()) {
                $pelimpahan = $this->pelimpahanService->distribute(
                    $unplacedPendaftaran,
                    $nilaiLeger,
                    $activePakets,
                    $kriteriaBobot,
                    $kuota,
                    $rankPerPaket,
                    $studentLogs,
                    $paketTiebreakerMapels,
                    $defaultTiebreakerMapels,
                    $this,
                    ['batas_minimum_skor' => $batasMinimumSkor]
                );

                foreach ($pelimpahan['results'] as $siswaId => $res) {
                    $resultsBySiswa[$siswaId] = $res;
                    if ($res['paket_menu_pilihan_id'] !== null) {
                        $placedStudents[$siswaId] = true;
                    }
                }

                $kuota = $pelimpahan['kuota'];
                $rankPerPaket = $pelimpahan['rank_per_paket'];
                $placedPelimpahanCount = $pelimpahan['stats']['pelimpahan'];
                $perluVerifikasiCount = $pelimpahan['stats']['perlu_verifikasi'];
                $kuotaPenuhCount = $pelimpahan['stats']['kuota_penuh'];
            } else {
                foreach ($unplacedPendaftaran as $pendaftaran) {
                    $siswaId = $pendaftaran->siswa_id;
                    $leger = $nilaiLeger->get($siswaId);
                    $firstChoice = $pendaftaran->detailPendaftaran->first();
                    $hasLeger = $leger !== null && is_array($leger->nilai_json) && ! empty($leger->nilai_json);
                    $mekanisme = $hasLeger ? 'Kuota Penuh' : 'Perlu Verifikasi';

                    if ($mekanisme === 'Perlu Verifikasi') {
                        $perluVerifikasiCount++;
                        $studentLogs[$siswaId][] = 'Data nilai leger siswa tidak tersedia atau kosong. Status: PERLU VERIFIKASI.';
                    } else {
                        $kuotaPenuhCount++;
                        $studentLogs[$siswaId][] = 'Siswa tidak berhasil lolos di semua pilihan prioritas. Status: TERLEMPAR / KUOTA PENUH.';
                    }

                    if ($firstChoice) {
                        $resultsBySiswa[$siswaId] = [
                            'siswa_id' => $siswaId,
                            'paket_menu_pilihan_id' => null,
                            'pilihan_ke_diterima' => null,
                            'rank_pada_pilihan' => null,
                            'skor_penempatan' => $hasLeger
                                ? $this->calculateScore($leger, $kriteriaBobot->get($firstChoice->paket_menu_pilihan_id, collect()))
                                : 0,
                            'rata_6_mapel' => $leger?->rata_6_mapel ?? 0,
                            'mekanisme' => $mekanisme,
                            'is_tie_case' => false,
                            'tiebreaker_reason' => null,
                            'riwayat_proses' => json_encode($studentLogs[$siswaId] ?? []),
                        ];
                    }
                }
            }
        }

        $results = array_values($resultsBySiswa);

        // Save to database unless running simulation/preview mode
        if (! $simulasi) {
            $now = now();
            DB::transaction(function () use ($results, $now, $periodeId, $pertahankanManual) {
                $deleteQuery = HasilSeleksi::where('periode_pendaftaran_id', $periodeId);
                if ($pertahankanManual) {
                    $deleteQuery->where('is_manual_override', false);
                }
                $deleteQuery->delete();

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
        }

        $preservedManualCount = count($preservedManualSiswaIds);
        $totalPlaced = $placedRegulerCount + $placedPelimpahanCount + $preservedManualCount;
        $totalUnplaced = $perluVerifikasiCount + $kuotaPenuhCount;

        $response = [
            'success' => true,
            'message' => $simulasi
                ? 'Simulasi penempatan berhasil dijalankan.'
                : 'Proses penempatan berhasil dijalankan.',
            'simulasi' => $simulasi,
            'processed' => count($results) + $preservedManualCount,
            'placed' => $totalPlaced,
            'placed_reguler' => $placedRegulerCount,
            'placed_pelimpahan' => $placedPelimpahanCount,
            'perlu_verifikasi' => $perluVerifikasiCount,
            'kuota_penuh' => $kuotaPenuhCount,
            'preserved_manual' => $preservedManualCount,
            'unplaced' => $totalUnplaced,
        ];

        if ($simulasi) {
            $response['preview'] = $results;
        }

        return $response;
    }

    /**
     * Menggabungkan dan menghitung rata-rata nilai semester (Ganjil & Genap) per siswa
     * untuk digunakan dalam perhitungan skor penempatan periode terpilih.
     */
    private function resolveAveragedLegers($siswaIds, ?string $tahunAjaran = null)
    {
        $legersBySiswa = NilaiLegerSiswa::whereIn('siswa_id', $siswaIds)
            ->get()
            ->groupBy('siswa_id');

        return $legersBySiswa->map(function ($legers) use ($tahunAjaran) {
            if ($tahunAjaran !== null) {
                $matching = $legers->where('tahun_ajaran', $tahunAjaran);
                if ($matching->isNotEmpty()) {
                    $legers = $matching->values();
                }
            }

            if ($legers->count() === 1) {
                return $legers->first();
            }

            $subjectScores = [];
            $rata6List = [];
            $rataAllList = [];

            foreach ($legers as $leger) {
                if (is_array($leger->nilai_json)) {
                    foreach ($leger->nilai_json as $mapel => $nilai) {
                        if ($nilai !== null && is_numeric($nilai)) {
                            $subjectScores[$mapel][] = (float) $nilai;
                        }
                    }
                }
                if ($leger->rata_6_mapel !== null) {
                    $rata6List[] = (float) $leger->rata_6_mapel;
                }
                if ($leger->rata_keseluruhan !== null) {
                    $rataAllList[] = (float) $leger->rata_keseluruhan;
                }
            }

            $averagedJson = [];
            foreach ($subjectScores as $mapel => $scores) {
                $averagedJson[$mapel] = round(array_sum($scores) / count($scores), 2);
            }

            $averaged = new NilaiLegerSiswa;
            $averaged->siswa_id = $legers->first()->siswa_id;
            $averaged->tahun_ajaran = $tahunAjaran ?? $legers->first()->tahun_ajaran;
            $averaged->semester = 'Rata-rata';
            $averaged->nilai_json = $averagedJson;
            $averaged->rata_6_mapel = count($rata6List) > 0 ? round(array_sum($rata6List) / count($rata6List), 2) : 0.00;
            $averaged->rata_keseluruhan = count($rataAllList) > 0 ? round(array_sum($rataAllList) / count($rataAllList), 2) : 0.00;

            return $averaged;
        });
    }

    /**
     * Calculate placement score based on kriteria bobot.
     */
    public function calculateScore(?NilaiLegerSiswa $leger, $kriteriaBobot): float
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
     * Mengambil daftar nama mapel prioritas tiebreaker untuk kelas tertentu (fallback ke default global).
     */
    private function resolveTiebreakerMapelsForPaket(PaketMenuPilihan $paket, array $defaultMapels, array $mapelNamesById): array
    {
        $raw = $paket->tiebreaker_rules;
        if (is_array($raw) && ! empty($raw['mapel_ids']) && is_array($raw['mapel_ids'])) {
            $names = [];
            foreach ($raw['mapel_ids'] as $id) {
                if (isset($mapelNamesById[$id])) {
                    $names[] = $mapelNamesById[$id];
                }
            }
            if (! empty($names)) {
                return $names;
            }
        }

        return $defaultMapels;
    }

    /**
     * Menghitung total nilai prioritas tiebreaker siswa berdasarkan daftar mapel prioritas.
     */
    public function calculatePriorityScore(array $nilaiJson, array $mapelNames): float
    {
        $score = 0.0;
        foreach ($mapelNames as $mapel) {
            $score += (float) ($nilaiJson[$mapel] ?? 0);
        }

        return $score;
    }

    /**
     * Membandingkan dua kandidat berdasarkan skor penempatan lalu nilai prioritas tiebreaker.
     */
    public function compareCandidates(array $a, array $b): int
    {
        if ($a['skor_penempatan'] !== $b['skor_penempatan']) {
            return $b['skor_penempatan'] <=> $a['skor_penempatan'];
        }

        if ($a['tiebreaker_score'] !== $b['tiebreaker_score']) {
            return $b['tiebreaker_score'] <=> $a['tiebreaker_score'];
        }

        if ($a['rata_6_mapel'] !== $b['rata_6_mapel']) {
            return $b['rata_6_mapel'] <=> $a['rata_6_mapel'];
        }

        if ($a['tanggal_submit'] != $b['tanggal_submit']) {
            return $a['tanggal_submit'] <=> $b['tanggal_submit'];
        }

        return $a['siswa_id'] <=> $b['siswa_id'];
    }

    /**
     * Menghasilkan penjelasan singkat kriteria yang memecah nilai sama.
     */
    public function describeTieResolution(array $winner, array $loser, bool $isWinner): string
    {
        if ($winner['tiebreaker_score'] !== $loser['tiebreaker_score']) {
            return ($isWinner ? 'Unggul' : 'Kalah')." pada nilai prioritas ({$winner['tiebreaker_score']} vs {$loser['tiebreaker_score']})";
        }

        if ($winner['rata_6_mapel'] !== $loser['rata_6_mapel']) {
            return ($isWinner ? 'Unggul' : 'Kalah')." pada rata-rata 6 mapel ({$winner['rata_6_mapel']} vs {$loser['rata_6_mapel']})";
        }

        if ($winner['tanggal_submit'] != $loser['tanggal_submit']) {
            return $isWinner ? 'Waktu submit pendaftaran lebih awal' : 'Waktu submit pendaftaran lebih akhir';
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
        $nilaiLeger = $this->resolveAveragedLegers($siswaIds, $periode->tahun_ajaran);
        $hasilBySiswa = HasilSeleksi::with('paketMenuPilihan')
            ->where('periode_pendaftaran_id', $periodeId)
            ->get()
            ->keyBy('siswa_id');

        $kriteriaBobot = KriteriaBobotMenu::with('mataPelajaran')
            ->whereIn('paket_menu_pilihan_id', $pakets->pluck('id'))
            ->get()
            ->groupBy('paket_menu_pilihan_id');

        $mapelNamesById = MasterMataPelajaran::pluck('nama_mapel', 'id')->toArray();
        $defaultTiebreakerMapels = MasterMataPelajaran::where('is_tiebreaker_default', true)->pluck('nama_mapel')->toArray();

        $tieCases = [];

        foreach ($pakets as $paket) {
            $paketTiebreakerMapels = $this->resolveTiebreakerMapelsForPaket($paket, $defaultTiebreakerMapels, $mapelNamesById);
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
                $tiebreakerScore = $this->calculatePriorityScore($nilaiJson, $paketTiebreakerMapels);
                $rata6Mapel = (float) ($leger?->rata_6_mapel ?? 0);

                $candidates[] = [
                    'siswa_id' => $pendaftaran->siswa_id,
                    'hasil_id' => $hasil?->id,
                    'nama_lengkap' => $pendaftaran->siswa?->nama_lengkap ?? '-',
                    'nisn' => $pendaftaran->siswa?->nisn ?? '-',
                    'urutan_pilihan' => $detail->urutan_pilihan,
                    'skor_penempatan' => $skor,
                    'tiebreaker_score' => $tiebreakerScore,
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
