<?php

namespace App\Services;

use App\Models\NilaiLegerSiswa;
use Illuminate\Support\Collection;

class PelimpahanKompetensiService
{
    /**
     * Distribusikan siswa yang belum ditempatkan pada seleksi reguler ke paket aktif lain
     * berdasarkan kecocokan skor nilai dan bobot kriteria menggunakan deferred acceptance.
     *
     * @param  Collection<int, \App\Models\PendaftaranPilihan>  $unplacedPendaftaran
     * @param  Collection<string, NilaiLegerSiswa>  $nilaiLeger
     * @param  Collection<int, \App\Models\PaketMenuPilihan>  $activePakets
     * @param  Collection<string, Collection<int, \App\Models\KriteriaBobotMenu>>  $kriteriaBobot
     * @param  array<string, array{kapasitas: int, terisi: int}>  $kuota
     * @param  array<string, int>  $rankPerPaket
     * @param  array<string, array<int, string>>  $studentLogs
     * @param  array<string, array<int, string>>  $paketTiebreakerMapels
     * @param  array<int, string>  $defaultTiebreakerMapels
     * @param  array{batas_minimum_skor?: float|null}  $options
     * @return array{
     *   results: array<string, array<string, mixed>>,
     *   logs: array<string, array<int, string>>,
     *   kuota: array<string, array{kapasitas: int, terisi: int}>,
     *   rank_per_paket: array<string, int>,
     *   stats: array{pelimpahan: int, perlu_verifikasi: int, kuota_penuh: int}
     * }
     */
    public function distribute(
        Collection $unplacedPendaftaran,
        Collection $nilaiLeger,
        Collection $activePakets,
        Collection $kriteriaBobot,
        array $kuota,
        array $rankPerPaket,
        array $studentLogs,
        array $paketTiebreakerMapels,
        array $defaultTiebreakerMapels,
        PenjurusanPlacementService $placementService,
        array $options = []
    ): array {
        $batasMinimumSkor = isset($options['batas_minimum_skor']) && $options['batas_minimum_skor'] !== null
            ? (float) $options['batas_minimum_skor']
            : null;

        $paketNames = $activePakets->pluck('nama_menu', 'id')->toArray();

        // Hitung sisa kuota yang tersedia setelah seleksi reguler & manual override yang dipertahankan
        $remainingQuota = [];
        foreach ($activePakets as $paket) {
            $kapasitas = (int) ($kuota[$paket->id]['kapasitas'] ?? $paket->kuota_kapasitas);
            $terisi = (int) ($kuota[$paket->id]['terisi'] ?? 0);
            $remainingQuota[$paket->id] = max(0, $kapasitas - $terisi);
        }

        $allEvaluations = [];
        $eligibleCandidates = [];
        $studentMeta = [];

        foreach ($unplacedPendaftaran as $pendaftaran) {
            $siswaId = $pendaftaran->siswa_id;
            $leger = $nilaiLeger->get($siswaId);
            $nilaiJson = $leger?->nilai_json ?? [];
            $rata6Mapel = (float) ($leger?->rata_6_mapel ?? 0);
            $hasLeger = $leger !== null && is_array($nilaiJson) && ! empty($nilaiJson);

            $studentMeta[$siswaId] = [
                'leger' => $leger,
                'has_leger' => $hasLeger,
                'rata_6_mapel' => $rata6Mapel,
                'first_choice' => $pendaftaran->detailPendaftaran->first(),
                'tanggal_submit' => $pendaftaran->tanggal_submit,
            ];

            $evaluations = [];
            foreach ($activePakets as $paket) {
                $paketId = $paket->id;
                $bobotList = $kriteriaBobot->get($paketId, collect());
                $validation = $this->validateCompleteness($hasLeger, $nilaiJson, $bobotList);

                $skor = $hasLeger
                    ? $placementService->calculateScore($leger, $bobotList)
                    : 0.0;

                $tiebreakerScore = $hasLeger
                    ? $placementService->calculatePriorityScore(
                        $nilaiJson,
                        $paketTiebreakerMapels[$paketId] ?? $defaultTiebreakerMapels
                    )
                    : 0.0;

                $memenuhiBatas = $batasMinimumSkor === null || $skor >= $batasMinimumSkor;

                $evaluations[] = [
                    'siswa_id' => $siswaId,
                    'paket_id' => $paketId,
                    'nama_paket' => $paket->nama_menu,
                    'skor_penempatan' => $skor,
                    'tiebreaker_score' => $tiebreakerScore,
                    'rata_6_mapel' => $rata6Mapel,
                    'tanggal_submit' => $pendaftaran->tanggal_submit,
                    'data_lengkap' => $validation['data_lengkap'],
                    'incomplete_reason' => $validation['reason'],
                    'memenuhi_batas' => $memenuhiBatas,
                    'sisa_kuota' => $remainingQuota[$paketId] ?? 0,
                ];
            }

            // Urutkan kandidat paket untuk siswa ini berdasarkan kecocokan skor tertinggi
            usort($evaluations, function (array $a, array $b) {
                if ($a['data_lengkap'] !== $b['data_lengkap']) {
                    return $a['data_lengkap'] ? -1 : 1;
                }
                if ($a['skor_penempatan'] !== $b['skor_penempatan']) {
                    return $b['skor_penempatan'] <=> $a['skor_penempatan'];
                }
                if ($a['tiebreaker_score'] !== $b['tiebreaker_score']) {
                    return $b['tiebreaker_score'] <=> $a['tiebreaker_score'];
                }

                return $a['paket_id'] <=> $b['paket_id'];
            });

            $allEvaluations[$siswaId] = $evaluations;
            $eligibleCandidates[$siswaId] = array_values(array_filter(
                $evaluations,
                fn (array $e) => $e['memenuhi_batas'] && $e['sisa_kuota'] > 0
            ));
        }

        // Batch / Deferred Acceptance distribution agar hasil tidak bergantung pada urutan data siswa
        $heldByPaket = [];
        $displacedByPaket = [];
        $studentPointer = [];
        $tentativelyPlaced = [];

        foreach ($unplacedPendaftaran as $pendaftaran) {
            $studentPointer[$pendaftaran->siswa_id] = 0;
        }

        while (true) {
            $proposalsByPaket = [];

            foreach ($unplacedPendaftaran as $pendaftaran) {
                $siswaId = $pendaftaran->siswa_id;
                if (isset($tentativelyPlaced[$siswaId])) {
                    continue;
                }

                $pointer = $studentPointer[$siswaId] ?? 0;
                $candidates = $eligibleCandidates[$siswaId] ?? [];
                if ($pointer >= count($candidates)) {
                    continue;
                }

                $candidate = $candidates[$pointer];
                $proposalsByPaket[$candidate['paket_id']][] = $candidate;
            }

            if (empty($proposalsByPaket)) {
                break;
            }

            foreach ($proposalsByPaket as $paketId => $newProposals) {
                $cap = $remainingQuota[$paketId] ?? 0;
                $currentHeld = $heldByPaket[$paketId] ?? [];
                $merged = array_merge($currentHeld, $newProposals);

                usort($merged, fn (array $a, array $b) => $placementService->compareCandidates($a, $b));

                $accepted = array_slice($merged, 0, $cap);
                $rejected = array_slice($merged, $cap);

                $heldByPaket[$paketId] = $accepted;

                foreach ($accepted as $acc) {
                    $tentativelyPlaced[$acc['siswa_id']] = $paketId;
                }

                foreach ($rejected as $rej) {
                    $rejSiswaId = $rej['siswa_id'];
                    unset($tentativelyPlaced[$rejSiswaId]);
                    $studentPointer[$rejSiswaId] = ($studentPointer[$rejSiswaId] ?? 0) + 1;
                    $displacedByPaket[$paketId][$rejSiswaId] = $rej;
                }
            }
        }

        // Bangun hasil akhir & riwayat proses
        $resultsBySiswa = [];
        $pelimpahanCount = 0;
        $perluVerifikasiCount = 0;
        $kuotaPenuhCount = 0;

        foreach ($heldByPaket as $paketId => $acceptedList) {
            if (empty($acceptedList)) {
                continue;
            }

            $cutoffScore = end($acceptedList)['skor_penempatan'];
            $displacedAtCutoff = array_filter(
                $displacedByPaket[$paketId] ?? [],
                fn (array $c) => $c['skor_penempatan'] === $cutoffScore
            );
            $sampleLoser = ! empty($displacedAtCutoff) ? reset($displacedAtCutoff) : null;

            foreach ($acceptedList as $winner) {
                $siswaId = $winner['siswa_id'];
                $rankPerPaket[$paketId] = ($rankPerPaket[$paketId] ?? 0) + 1;
                $rank = $rankPerPaket[$paketId];
                $kuota[$paketId]['terisi'] = ($kuota[$paketId]['terisi'] ?? 0) + 1;

                $isTieCase = $sampleLoser !== null && $winner['skor_penempatan'] === $cutoffScore;
                $tieReason = $isTieCase
                    ? $placementService->describeTieResolution($winner, $sampleLoser, true)
                    : null;

                $this->appendPelimpahanLogs(
                    $studentLogs[$siswaId],
                    $allEvaluations[$siswaId] ?? [],
                    $paketNames[$paketId] ?? $winner['nama_paket'],
                    $winner['skor_penempatan'],
                    $rank,
                    $batasMinimumSkor
                );

                $resultsBySiswa[$siswaId] = [
                    'siswa_id' => $siswaId,
                    'paket_menu_pilihan_id' => $paketId,
                    'pilihan_ke_diterima' => null,
                    'rank_pada_pilihan' => $rank,
                    'skor_penempatan' => $winner['skor_penempatan'],
                    'rata_6_mapel' => $winner['rata_6_mapel'],
                    'mekanisme' => 'Pelimpahan Kompetensi',
                    'is_tie_case' => $isTieCase,
                    'tiebreaker_reason' => $tieReason,
                    'riwayat_proses' => json_encode($studentLogs[$siswaId]),
                ];

                $pelimpahanCount++;
            }
        }

        // Tangani siswa yang tetap belum tertampung setelah pelimpahan
        foreach ($unplacedPendaftaran as $pendaftaran) {
            $siswaId = $pendaftaran->siswa_id;
            if (isset($resultsBySiswa[$siswaId])) {
                continue;
            }

            $meta = $studentMeta[$siswaId];
            $evaluations = $allEvaluations[$siswaId] ?? [];

            $mekanisme = 'Kuota Penuh';
            $kuotaPenuhCount++;

            $this->appendUnplacedLogs(
                $studentLogs[$siswaId],
                $evaluations,
                $meta['has_leger'],
                $mekanisme,
                $batasMinimumSkor
            );

            $firstChoice = $meta['first_choice'];
            $fallbackScore = 0.0;
            if ($meta['has_leger'] && $firstChoice) {
                $fallbackScore = $placementService->calculateScore(
                    $meta['leger'],
                    $kriteriaBobot->get($firstChoice->paket_menu_pilihan_id, collect())
                );
            }

            $resultsBySiswa[$siswaId] = [
                'siswa_id' => $siswaId,
                'paket_menu_pilihan_id' => null,
                'pilihan_ke_diterima' => null,
                'rank_pada_pilihan' => null,
                'skor_penempatan' => $fallbackScore,
                'rata_6_mapel' => $meta['rata_6_mapel'],
                'mekanisme' => $mekanisme,
                'is_tie_case' => false,
                'tiebreaker_reason' => null,
                'riwayat_proses' => json_encode($studentLogs[$siswaId] ?? []),
            ];
        }

        return [
            'results' => $resultsBySiswa,
            'logs' => $studentLogs,
            'kuota' => $kuota,
            'rank_per_paket' => $rankPerPaket,
            'stats' => [
                'pelimpahan' => $pelimpahanCount,
                'perlu_verifikasi' => $perluVerifikasiCount,
                'kuota_penuh' => $kuotaPenuhCount,
            ],
        ];
    }

    /**
     * Memvalidasi kelengkapan nilai siswa dan konfigurasi bobot kriteria paket.
     *
     * @param  array<string, mixed>  $nilaiJson
     * @param  Collection<int, \App\Models\KriteriaBobotMenu>  $bobotList
     * @return array{data_lengkap: bool, reason: string|null}
     */
    private function validateCompleteness(bool $hasLeger, array $nilaiJson, Collection $bobotList): array
    {
        if (! $hasLeger) {
            return [
                'data_lengkap' => false,
                'reason' => 'Data nilai leger siswa tidak tersedia atau kosong',
            ];
        }

        if ($bobotList->isEmpty()) {
            return [
                'data_lengkap' => false,
                'reason' => 'Bobot kriteria mata pelajaran belum dikonfigurasi',
            ];
        }

        $missingMapels = [];
        foreach ($bobotList as $kb) {
            $mapelNama = $kb->mataPelajaran?->nama_mapel;
            if (! $mapelNama || ! isset($nilaiJson[$mapelNama]) || ! is_numeric($nilaiJson[$mapelNama])) {
                $missingMapels[] = $mapelNama ?: 'Mapel tidak dikenal';
            }
        }

        if (! empty($missingMapels)) {
            return [
                'data_lengkap' => false,
                'reason' => 'Nilai mata pelajaran belum lengkap ('.implode(', ', $missingMapels).')',
            ];
        }

        return [
            'data_lengkap' => true,
            'reason' => null,
        ];
    }

    /**
     * Menambahkan catatan ranking kecocokan dan hasil pelimpahan ke riwayat proses siswa.
     *
     * @param  array<int, string>  $logs
     * @param  array<int, array<string, mixed>>  $evaluations
     */
    private function appendPelimpahanLogs(
        array &$logs,
        array $evaluations,
        string $assignedPaketName,
        float $assignedScore,
        int $rank,
        ?float $batasMinimumSkor
    ): void {
        $rankingParts = $this->formatRankingSummary($evaluations, $batasMinimumSkor);
        if (! empty($rankingParts)) {
            $logs[] = 'Evaluasi Pelimpahan Kompetensi (Ranking Kecocokan): '.implode('; ', $rankingParts).'.';
        }

        $logs[] = "Ditempatkan melalui Pelimpahan Kompetensi ke {$assignedPaketName} (Skor Kecocokan: {$assignedScore}, Peringkat: {$rank}). Status: PELIMPAHAN KOMPETENSI.";
    }

    /**
     * Menambahkan catatan evaluasi pelimpahan bagi siswa yang belum tertampung.
     *
     * @param  array<int, string>  $logs
     * @param  array<int, array<string, mixed>>  $evaluations
     */
    private function appendUnplacedLogs(
        array &$logs,
        array $evaluations,
        bool $hasLeger,
        string $mekanisme,
        ?float $batasMinimumSkor
    ): void {
        if (! $hasLeger) {
            $logs[] = 'Evaluasi Pelimpahan Kompetensi dilewati: data nilai leger siswa tidak tersedia atau belum lengkap. Status: PERLU VERIFIKASI.';

            return;
        }

        $rankingParts = $this->formatRankingSummary($evaluations, $batasMinimumSkor);
        if (! empty($rankingParts)) {
            $logs[] = 'Evaluasi Pelimpahan Kompetensi (Ranking Kecocokan): '.implode('; ', $rankingParts).'.';
        }

        if ($mekanisme === 'Perlu Verifikasi') {
            $logs[] = 'Terdapat kelas aktif dengan kuota tersedia yang tidak dapat dievaluasi karena kelengkapan nilai/bobot belum terpenuhi. Status: PERLU VERIFIKASI.';
        } else {
            $logs[] = 'Tidak ada kelas alternatif dengan kuota dan skor yang memenuhi syarat. Status: TERLEMPAR / KUOTA PENUH.';
        }
    }

    /**
     * Menyusun ringkasan peringkat paket dan alasan bila dilewati.
     *
     * @param  array<int, array<string, mixed>>  $evaluations
     * @return array<int, string>
     */
    private function formatRankingSummary(array $evaluations, ?float $batasMinimumSkor): array
    {
        $parts = [];
        foreach ($evaluations as $index => $eval) {
            $no = $index + 1;
            $label = "{$no}. {$eval['nama_paket']}";

            if (! $eval['data_lengkap']) {
                $parts[] = "{$label} (Dilewati: {$eval['incomplete_reason']})";
                continue;
            }

            if ($batasMinimumSkor !== null && ! $eval['memenuhi_batas']) {
                $parts[] = "{$label} (Skor {$eval['skor_penempatan']} - Dilewati: di bawah batas minimum {$batasMinimumSkor})";
                continue;
            }

            if ($eval['sisa_kuota'] <= 0) {
                $parts[] = "{$label} (Skor {$eval['skor_penempatan']} - Dilewati: kuota penuh)";
                continue;
            }

            $parts[] = "{$label} (Skor {$eval['skor_penempatan']})";
        }

        return $parts;
    }
}
