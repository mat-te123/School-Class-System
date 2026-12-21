<?php

namespace App\Services;

use App\Models\DetailNilaiSiswa;
use App\Models\KelasAsal;
use App\Models\Ketidakhadiran;
use App\Models\MasterMataPelajaran;
use App\Models\NilaiLegerSiswa;
use App\Models\RiwayatUploadLeger;
use App\Models\Siswa;
use Exception;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use ZipArchive;

class LegerImportService
{
    /**
     * Mengekstrak file XLSX Leger dan mengimpor seluruh data ke database secara instan (< 0.5 detik).
     *
     * @param  string  $filePath  Path lengkap file XLSX di disk.
     * @param  string|null  $uploadedBy  ID user pengunggah.
     * @param  string|null  $kelasAsalId  ID kelas asal dari form request.
     * @param  string|null  $angkatanFromForm  Angkatan dari form request (digunakan untuk riwayat_upload_leger).
     * @param  bool  $appendNewSubjectsOnly  Jika true dan leger sudah ada, hanya menambahkan mata pelajaran baru tanpa menimpa nilai lama.
     * @return array Ringkasan hasil impor.
     *
     * @throws Exception
     */
    public function importFromXlsx(string $filePath, ?string $uploadedBy = null, ?string $kelasAsalId = null, ?string $angkatanFromForm = null, bool $appendNewSubjectsOnly = false, ?string $forcedSemester = null): array
    {
        $uploadedBy = $uploadedBy ?? Auth::id();

        if (! file_exists($filePath)) {
            throw new Exception("File XLSX tidak ditemukan pada path: {$filePath}");
        }

        // 1. Ekstrak data mentah dari XML XLSX
        $rawRows = $this->parseXlsxXml($filePath);

        if (empty($rawRows)) {
            throw new Exception('Gagal membaca struktur atau data dari file XLSX.');
        }

        // 2. Ekstrak Metadata (Tahun Ajaran, Semester, Kelas) dari header Excel
        $metadata = $this->extractMetadata($rawRows);
        if (! empty($forcedSemester)) {
            $metadata['semester'] = ucfirst(strtolower(trim($forcedSemester)));
        }

        // Penentuan Model Kelas Asal (dari parameter kelas_asal_id, atau fallback ke metadata Excel)
        $kelasAsalModel = null;
        if (! empty($kelasAsalId)) {
            $kelasAsalModel = KelasAsal::where('id', $kelasAsalId)
                ->orWhere('nama_kelas', $kelasAsalId)
                ->first();
        }

        if (! $kelasAsalModel) {
            $kelasNama = $metadata['kelas_asal'] ?? 'X A';
            $kelasAsalModel = KelasAsal::firstOrCreate(
                ['nama_kelas' => $kelasNama],
                ['id' => (string) Str::uuid(), 'tingkat' => 'X']
            );
        } else {
            $kelasNama = $kelasAsalModel->nama_kelas;
        }

        // Angkatan untuk riwayat_upload_leger & data siswa: ambil 4 digit tahun pertama (contoh: "2024/2025" -> "2024")
        $rawAngkatan = ! empty($angkatanFromForm) ? $angkatanFromForm : ($metadata['tahun_ajaran'] ?? date('Y'));
        $angkatan = $this->extractTahunAngkatan($rawAngkatan);

        // 2b. Cek Batasan 1 Kelas, Angkatan, & Semester Hanya Boleh 1 File Excel Leger (kecuali mode append mapel baru)
        $semester = $metadata['semester'];
        $existingUpload = RiwayatUploadLeger::where('nama_kelas', $kelasNama)
            ->where('angkatan', $angkatan)
            ->where('semester', $semester)
            ->where('status', 'completed')
            ->first();

        if ($existingUpload && ! $appendNewSubjectsOnly) {
            throw new Exception("File Leger Excel untuk Kelas '{$kelasNama}' Angkatan '{$angkatan}' Semester '{$semester}' sudah pernah diunggah ({$existingUpload->file_name}). Satu kelas, angkatan, dan semester hanya diizinkan mengunggah 1 file Excel.");
        }

        $isAppendMode = $existingUpload !== null && $appendNewSubjectsOnly;

        // 3. Ekstrak Header Mata Pelajaran dan Posisi Kolom
        $columnsMap = $this->extractColumnsMap($rawRows);

        $importedSiswaCount = 0;
        $importedNilaiCount = 0;
        $addedNewSubjectsCount = 0;

        // 4. Proses Impor Data secara Teroptimasi Maksimal (< 0.5s) dalam DB Transaction
        DB::transaction(function () use ($rawRows, $metadata, $columnsMap, &$importedSiswaCount, &$importedNilaiCount, &$addedNewSubjectsCount, $kelasNama, $angkatan, $filePath, $uploadedBy, $kelasAsalModel, $isAppendMode) {
            // A. Batch Pre-fetch & Bulk Insert Master Mata Pelajaran Unik (1 Query)
            $allKodes = [];
            $allMapelData = [];
            foreach ($columnsMap['subjects'] as $col => $mapelName) {
                $kodeMapel = Str::slug($mapelName, '_');
                $allKodes[$col] = $kodeMapel;
                if (! isset($allMapelData[$kodeMapel])) {
                    $allMapelData[$kodeMapel] = [
                        'id' => (string) Str::uuid(),
                        'kode_mapel' => $kodeMapel,
                        'nama_mapel' => $mapelName,
                        'kelompok_mapel' => 'umum',
                        'is_active' => true,
                    ];
                }
            }

            $existingMapels = MasterMataPelajaran::whereIn('kode_mapel', array_keys($allMapelData))->get()->keyBy('kode_mapel');
            $newMapelsToInsert = [];

            foreach ($allMapelData as $kodeMapel => $m) {
                if (! isset($existingMapels[$kodeMapel])) {
                    $newMapelsToInsert[] = $m;
                }
            }

            if (! empty($newMapelsToInsert)) {
                MasterMataPelajaran::insert($newMapelsToInsert);
                $existingMapels = MasterMataPelajaran::whereIn('kode_mapel', array_keys($allMapelData))->get()->keyBy('kode_mapel');
            }

            $mapelModelMap = [];
            foreach ($allKodes as $col => $kodeMapel) {
                $mapelModelMap[$col] = $existingMapels[$kodeMapel];
            }

            // B. Kumpulkan seluruh baris siswa dari file Excel
            $siswaList = [];
            $nisnList = [];

            foreach ($rawRows as $rowNum => $rowCells) {
                if ($rowNum < 8) {
                    continue;
                } // Baris header

                $nisn = trim($rowCells['C'] ?? '');
                $namaLengkap = trim($rowCells['B'] ?? '');
                $nis = trim($rowCells['D'] ?? '');

                if (empty($nisn) || empty($namaLengkap)) {
                    continue;
                }

                $siswaList[$nisn] = [
                    'nis' => $nis ?: $nisn,
                    'nama_lengkap' => $namaLengkap,
                    'row_cells' => $rowCells,
                ];
                $nisnList[] = $nisn;
            }

            if (empty($siswaList)) {
                return;
            }

            // C. Pre-fetch Siswa & Leger yang sudah ada
            $existingSiswa = Siswa::whereIn('nisn', $nisnList)->get()->keyBy('nisn');
            $siswaIdsExisting = $existingSiswa->pluck('id')->all();

            $existingLeger = ! empty($siswaIdsExisting)
                ? NilaiLegerSiswa::whereIn('siswa_id', $siswaIdsExisting)
                    ->where('tahun_ajaran', $metadata['tahun_ajaran'])
                    ->where('semester', $metadata['semester'])
                    ->get()
                    ->keyBy('siswa_id')
                : collect();

            $existingDetailByLeger = ($isAppendMode && $existingLeger->isNotEmpty())
                ? DetailNilaiSiswa::whereIn('nilai_leger_siswa_id', $existingLeger->pluck('id')->all())
                    ->get()
                    ->groupBy('nilai_leger_siswa_id')
                : collect();

            $siswaUpserts = [];
            $siswaIdMap = [];
            $legerUpserts = [];
            $legerIds = [];
            $detailNilaiData = [];
            $ketidakhadiranInserts = [];

            foreach ($siswaList as $nisn => $data) {
                $siswaAlreadyExists = isset($existingSiswa[$nisn]);
                $siswaId = $siswaAlreadyExists ? $existingSiswa[$nisn]->id : (string) Str::uuid();
                $siswaIdMap[$nisn] = $siswaId;

                if (! $isAppendMode || ! $siswaAlreadyExists) {
                    $siswaUpserts[] = [
                        'id' => $siswaId,
                        'nisn' => $nisn,
                        'nis' => $data['nis'],
                        'nama_lengkap' => $data['nama_lengkap'],
                        'kelas_asal_id' => $kelasAsalModel->id,
                        'angkatan' => $angkatan,
                        'is_active' => false,
                    ];
                }

                $rowCells = $data['row_cells'];

                // 5 mapel utama untuk rata_6_mapel (nama kolom di Excel)
                $mapelUtama = ['B.IND', 'MTK-U', 'IPA', 'IPS', 'B.ING'];

                // Hitung Nilai & Rata-Rata
                $nilaiMapelList = [];
                foreach ($columnsMap['subjects'] as $col => $mapelName) {
                    $valStr = trim($rowCells[$col] ?? '');
                    if ($valStr !== '' && is_numeric($valStr)) {
                        $nilaiMapelList[$col] = [
                            'mapel_id' => $mapelModelMap[$col]->id,
                            'nama_mapel' => $mapelName,
                            'nilai' => (float) $valStr,
                        ];
                    }
                }

                $hasExistingLeger = $existingLeger->has($siswaId);
                $legerId = $hasExistingLeger ? $existingLeger[$siswaId]->id : (string) Str::uuid();
                $legerIds[] = $legerId;

                if ($isAppendMode && $hasExistingLeger) {
                    $existingLegerModel = $existingLeger[$siswaId];
                    $existingMapelIds = ($existingDetailByLeger->get($legerId) ?? collect())
                        ->pluck('master_mata_pelajaran_id')
                        ->flip()
                        ->all();

                    $nilaiJson = is_array($existingLegerModel->nilai_json) ? $existingLegerModel->nilai_json : [];
                    $newSubjectsForStudent = [];

                    foreach ($nilaiMapelList as $n) {
                        if (isset($existingMapelIds[$n['mapel_id']])) {
                            continue; // Mata pelajaran sudah ada: jangan timpa nilai lama
                        }
                        $newSubjectsForStudent[] = $n;
                        $nilaiJson[$n['nama_mapel']] = $n['nilai'];
                        $addedNewSubjectsCount++;
                    }

                    if (! empty($newSubjectsForStudent)) {
                        $totalNilai = 0.0;
                        $jumlahMapelAda = count($nilaiJson);
                        $totalNilai6Mapel = 0.0;
                        $jumlah6MapelAda = 0;

                        foreach ($nilaiJson as $mapelKey => $mapelScore) {
                            $scoreFloat = (float) $mapelScore;
                            $totalNilai += $scoreFloat;
                            if (in_array($mapelKey, $mapelUtama)) {
                                $totalNilai6Mapel += $scoreFloat;
                                $jumlah6MapelAda++;
                            }
                        }

                        $rataKeseluruhan = $jumlahMapelAda > 0 ? round($totalNilai / $jumlahMapelAda, 2) : 0.00;
                        $rata6Mapel = $jumlah6MapelAda > 0 ? round($totalNilai6Mapel / $jumlah6MapelAda, 2) : 0.00;

                        $legerUpserts[] = [
                            'id' => $legerId,
                            'siswa_id' => $siswaId,
                            'tahun_ajaran' => $metadata['tahun_ajaran'],
                            'semester' => $metadata['semester'],
                            'rata_6_mapel' => $rata6Mapel,
                            'rata_keseluruhan' => $rataKeseluruhan,
                            'nilai_json' => json_encode($nilaiJson),
                        ];

                        foreach ($newSubjectsForStudent as $n) {
                            $detailNilaiData[] = [
                                'id' => (string) Str::uuid(),
                                'nilai_leger_siswa_id' => $legerId,
                                'master_mata_pelajaran_id' => $n['mapel_id'],
                                'nilai_angka' => $n['nilai'],
                                'predikat' => $this->calculatePredikat($n['nilai']),
                            ];
                        }
                    }
                } else {
                    $totalNilai = 0.0;
                    $jumlahMapelAda = 0;
                    $totalNilai6Mapel = 0.0;
                    $jumlah6MapelAda = 0;
                    $nilaiJson = [];

                    foreach ($nilaiMapelList as $n) {
                        $totalNilai += $n['nilai'];
                        $jumlahMapelAda++;
                        $nilaiJson[$n['nama_mapel']] = $n['nilai'];

                        if (in_array($n['nama_mapel'], $mapelUtama)) {
                            $totalNilai6Mapel += $n['nilai'];
                            $jumlah6MapelAda++;
                        }

                        if ($isAppendMode) {
                            $addedNewSubjectsCount++;
                        }
                    }

                    $rataKeseluruhan = $jumlahMapelAda > 0 ? round($totalNilai / $jumlahMapelAda, 2) : 0.00;
                    $rata6Mapel = $jumlah6MapelAda > 0 ? round($totalNilai6Mapel / $jumlah6MapelAda, 2) : 0.00;

                    $legerUpserts[] = [
                        'id' => $legerId,
                        'siswa_id' => $siswaId,
                        'tahun_ajaran' => $metadata['tahun_ajaran'],
                        'semester' => $metadata['semester'],
                        'rata_6_mapel' => $rata6Mapel,
                        'rata_keseluruhan' => $rataKeseluruhan,
                        'nilai_json' => json_encode($nilaiJson),
                    ];

                    foreach ($nilaiMapelList as $n) {
                        $detailNilaiData[] = [
                            'id' => (string) Str::uuid(),
                            'nilai_leger_siswa_id' => $legerId,
                            'master_mata_pelajaran_id' => $n['mapel_id'],
                            'nilai_angka' => $n['nilai'],
                            'predikat' => $this->calculatePredikat($n['nilai']),
                        ];
                    }

                    $ketidakhadiranInserts[] = [
                        'id' => (string) Str::uuid(),
                        'siswa_id' => $siswaId,
                        'sakit' => (int) ($rowCells[$columnsMap['sakit']] ?? 0),
                        'izin' => (int) ($rowCells[$columnsMap['izin']] ?? 0),
                        'alpa' => (int) ($rowCells[$columnsMap['alpa']] ?? 0),
                    ];
                }
            }

            // D. Eksekusi Bulk Upsert & Bulk Insert
            if (! empty($siswaUpserts)) {
                if ($isAppendMode) {
                    Siswa::insert($siswaUpserts);
                } else {
                    Siswa::upsert($siswaUpserts, ['nisn'], ['nis', 'nama_lengkap', 'kelas_asal_id', 'angkatan', 'is_active']);
                }
            }
            $importedSiswaCount = count($siswaList);

            if (! empty($legerUpserts)) {
                NilaiLegerSiswa::upsert(
                    $legerUpserts,
                    ['siswa_id', 'tahun_ajaran', 'semester'],
                    ['rata_6_mapel', 'rata_keseluruhan', 'nilai_json']
                );
            }
            $importedNilaiCount = count($legerUpserts);

            if (! empty($legerIds)) {
                if (! $isAppendMode) {
                    DetailNilaiSiswa::whereIn('nilai_leger_siswa_id', $legerIds)->delete();
                }
                if (! empty($detailNilaiData)) {
                    foreach (array_chunk($detailNilaiData, 500) as $chunk) {
                        DetailNilaiSiswa::insert($chunk);
                    }
                }
            }

            if (! empty($siswaIdMap)) {
                if (! $isAppendMode) {
                    Ketidakhadiran::whereIn('siswa_id', array_values($siswaIdMap))->delete();
                }
                if (! empty($ketidakhadiranInserts)) {
                    Ketidakhadiran::insert($ketidakhadiranInserts);
                }
            }

            // Catat riwayat upload leger ke database
            RiwayatUploadLeger::updateOrInsert(
                [
                    'nama_kelas' => $kelasNama,
                    'angkatan' => $angkatan,
                    'semester' => $metadata['semester'],
                ],
                [
                    'id' => (string) Str::uuid(),
                    'kelas_asal_id' => $kelasAsalModel->id,
                    'file_name' => basename($filePath),
                    'file_path' => $filePath,
                    'jumlah_siswa' => $importedSiswaCount,
                    'status' => 'completed',
                    'uploaded_by' => $uploadedBy,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        });

        return [
            'success' => true,
            'mode' => $isAppendMode ? 'append_new_subjects' : 'full',
            'metadata' => $metadata,
            'imported_siswa' => $importedSiswaCount,
            'imported_leger' => $importedNilaiCount,
            'added_new_subjects' => $addedNewSubjectsCount,
        ];
    }

    /**
     * Parser XML native untuk membaca file XLSX.
     */
    private function parseXlsxXml(string $filePath): array
    {
        $zip = new ZipArchive;
        if ($zip->open($filePath) !== true) {
            return [];
        }

        // Shared strings
        $sharedStrings = [];
        if (($xmlStr = $zip->getFromName('xl/sharedStrings.xml')) !== false) {
            $xml = simplexml_load_string($xmlStr);
            foreach ($xml->si as $val) {
                if (isset($val->t)) {
                    $sharedStrings[] = (string) $val->t;
                } elseif (isset($val->r)) {
                    $text = '';
                    foreach ($val->r as $r) {
                        $text .= (string) $r->t;
                    }
                    $sharedStrings[] = $text;
                } else {
                    $sharedStrings[] = '';
                }
            }
        }

        // Sheet 1
        $rows = [];
        if (($sheetStr = $zip->getFromName('xl/worksheets/sheet1.xml')) !== false) {
            $sheetXml = simplexml_load_string($sheetStr);
            foreach ($sheetXml->sheetData->row as $row) {
                $rowNum = (int) $row['r'];
                $cells = [];
                foreach ($row->c as $c) {
                    $cellRef = (string) $c['r'];
                    $colLetter = preg_replace('/[0-9]/', '', $cellRef);
                    $t = (string) $c['t'];
                    $val = (string) $c->v;

                    if ($t === 's' && isset($sharedStrings[(int) $val])) {
                        $val = $sharedStrings[(int) $val];
                    }

                    $cells[$colLetter] = $val;
                }
                $rows[$rowNum] = $cells;
            }
        }

        $zip->close();

        return $rows;
    }

    /**
     * Ekstrak Metadata (Tahun Ajaran, Semester, Kelas).
     */
    private function extractMetadata(array $rows): array
    {
        $titleRow = $rows[1]['A'] ?? '';
        $tahunAjaran = '2024/2025';
        $semester = 'Genap';

        if (preg_match('/TAHUN PELAJARAN\s+([0-9\/]+)\s+(GENAP|GANJIL)/i', $titleRow, $matches)) {
            $tahunAjaran = $matches[1];
            $semester = ucfirst(strtolower($matches[2]));
        }

        $kelasRaw = $rows[3]['C'] ?? 'X A';
        $kelasAsal = trim(str_replace(':', '', $kelasRaw));

        return [
            'tahun_ajaran' => $tahunAjaran,
            'semester' => $semester,
            'kelas_asal' => $kelasAsal ?: 'X A',
        ];
    }

    /**
     * Memetakan kolom mata pelajaran dan ketidakhadiran dari header XLSX.
     */
    private function extractColumnsMap(array $rows): array
    {
        $row5 = $rows[5] ?? [];
        $subjects = [];

        // Kolom E sampai X adalah mata pelajaran
        foreach ($row5 as $colLetter => $valName) {
            $valName = trim($valName);
            if (in_array($colLetter, ['A', 'B', 'C', 'D', 'Y', 'Z', 'AA'])) {
                continue;
            }
            if (! empty($valName) && ! in_array($colLetter, ['AB', 'AC', 'AD', 'AE', 'AF', 'AG', 'AH', 'AI', 'AJ', 'AK', 'AL'])) {
                $subjects[$colLetter] = $valName;
            }
        }

        return [
            'subjects' => $subjects,
            'sakit' => 'Y',
            'izin' => 'Z',
            'alpa' => 'AA',
        ];
    }

    /**
     * Menghitung predikat nilai (A, B, C, D).
     */
    private function calculatePredikat(float $nilai): string
    {
        if ($nilai >= 90) {
            return 'A';
        }
        if ($nilai >= 80) {
            return 'B';
        }
        if ($nilai >= 70) {
            return 'C';
        }

        return 'D';
    }

    /**
     * Ekstrak 4 digit tahun pertama dari string angkatan/tahun ajaran.
     * Contoh: "2024/2025" -> "2024", "2024-2025" -> "2024", "2024" -> "2024".
     */
    private function extractTahunAngkatan(?string $angkatan): string
    {
        if (empty($angkatan)) {
            return date('Y');
        }

        if (preg_match('/(\d{4})/', trim($angkatan), $matches)) {
            return $matches[1];
        }

        return substr(trim($angkatan), 0, 4);
    }
}
