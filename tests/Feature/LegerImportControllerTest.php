<?php

namespace Tests\Feature;

use App\Jobs\ProcessLegerImportJob;
use App\Models\KelasAsal;
use App\Models\Ketidakhadiran;
use App\Models\MasterMataPelajaran;
use App\Models\NilaiLegerSiswa;
use App\Models\RiwayatUploadLeger;
use App\Models\Siswa;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class LegerImportControllerTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::create([
            'id' => (string) Str::uuid(),
            'username' => 'admin_leger',
            'password' => 'password123',
            'role' => 'admin',
            'is_active' => true,
        ]);
    }

    /**
     * Test 1: Sukses mengunggah file XLSX Leger secara Asynchronous (Queue Job).
     */
    public function test_async_leger_xlsx_upload_dispatches_queue_job(): void
    {
        Queue::fake();

        $kelas = KelasAsal::create([
            'id' => (string) Str::uuid(),
            'nama_kelas' => 'X A',
            'is_active' => true,
        ]);

        $samplePath = base_path('Leger_20242_X A.xlsx');
        if (file_exists($samplePath)) {
            $uploadedFile = new UploadedFile(
                $samplePath,
                'Leger_20242_X A.xlsx',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                null,
                true
            );
        } else {
            $uploadedFile = UploadedFile::fake()->create('Leger_20242_X A.xlsx', 10, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        }

        // Act: POST file ke /leger/import sebagai admin (wajib kelas_asal_id + angkatan)
        $response = $this->actingAs($this->admin, 'web')->postJson('/leger/import', [
            'file' => $uploadedFile,
            'kelas_asal_id' => $kelas->id,
            'angkatan' => '2024/2025',
        ]);

        // Assert: HTTP 202 Accepted & status queued
        $response->assertStatus(202)
            ->assertJson([
                'success' => true,
                'status' => 'queued',
            ]);

        // Assert: Job ProcessLegerImportJob berhasil masuk ke antrean queue
        Queue::assertPushed(ProcessLegerImportJob::class);
    }

    /**
     * Test 2: Sukses mengunggah file XLSX Leger secara Synchronous (?sync=1) dan pemetaan ke database.
     */
    public function test_sync_leger_xlsx_upload_and_database_import(): void
    {
        $samplePath = base_path('Leger_20242_X A.xlsx');
        if (! file_exists($samplePath)) {
            $this->markTestSkipped('Sample XLSX file Leger_20242_X A.xlsx not present for sync import test.');
        }

        $uploadedFile = new UploadedFile(
            $samplePath,
            'Leger_20242_X A.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true
        );

        // Act: POST file ke /leger/import?sync=1 sebagai admin (wajib kelas_asal_id + angkatan)
        $kelas = KelasAsal::create([
            'id' => (string) Str::uuid(),
            'nama_kelas' => 'X A',
            'is_active' => true,
        ]);

        $response = $this->actingAs($this->admin, 'web')->postJson('/leger/import?sync=1', [
            'file' => $uploadedFile,
            'kelas_asal_id' => $kelas->id,
            'angkatan' => '2024/2025',
        ]);

        // Assert: Respon JSON HTTP 200 OK
        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'message' => 'File XLSX Leger berhasil diimpor ke database secara langsung (sync).',
            ]);

        $importedSiswaCount = $response->json('summary.imported_siswa');
        $importedLegerCount = $response->json('summary.imported_leger');

        $this->assertGreaterThan(0, $importedSiswaCount);
        $this->assertGreaterThan(0, $importedLegerCount);

        // Assert: Seluruh data terimpor ke database
        $this->assertEquals($importedSiswaCount, Siswa::count());
        $this->assertEquals($importedLegerCount, NilaiLegerSiswa::count());
        $this->assertEquals($importedSiswaCount, Ketidakhadiran::count());
        $this->assertGreaterThan(0, MasterMataPelajaran::count());
    }

    /**
     * Test 3: Gagal jika tidak ada file yang diunggah.
     */
    public function test_import_fails_without_file(): void
    {
        $response = $this->actingAs($this->admin, 'web')->postJson('/leger/import', []);

        $response->assertStatus(422)
            ->assertJson([
                'success' => false,
                'message' => 'Validasi file gagal.',
            ])
            ->assertJsonStructure(['errors' => ['file']]);
    }

    /**
     * Test 4: Gagal jika format file bukan .xlsx atau .xls (misal .pdf).
     */
    public function test_import_fails_with_invalid_file_extension(): void
    {
        $file = UploadedFile::fake()->create('dokumen.pdf', 100, 'application/pdf');

        $response = $this->actingAs($this->admin, 'web')->postJson('/leger/import', [
            'file' => $file,
        ]);

        $response->assertStatus(422)
            ->assertJson([
                'success' => false,
                'message' => 'Validasi file gagal.',
            ])
            ->assertJsonStructure(['errors' => ['file']]);
    }

    public function test_import_with_explicit_kelas_asal_id(): void
    {
        Queue::fake();

        $kelas = KelasAsal::create([
            'id' => (string) Str::uuid(),
            'nama_kelas' => 'X B Khusus',
            'is_active' => true,
        ]);

        $samplePath = base_path('Leger_20242_X A.xlsx');
        if (file_exists($samplePath)) {
            $uploadedFile = new UploadedFile(
                $samplePath,
                'Leger_Custom.xlsx',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                null,
                true
            );
        } else {
            $uploadedFile = UploadedFile::fake()->create('Leger_Custom.xlsx', 10, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        }

        $response = $this->actingAs($this->admin, 'web')->postJson('/leger/import', [
            'file' => $uploadedFile,
            'kelas_asal_id' => $kelas->id,
            'angkatan' => '2024/2025',
        ]);

        $response->assertStatus(202)
            ->assertJson([
                'success' => true,
                'status' => 'queued',
                'kelas' => 'X B Khusus',
                'angkatan' => '2024',
            ]);

        Queue::assertPushed(ProcessLegerImportJob::class);
    }

    /**
     * Test: Gagal jika angkatan tidak diisi.
     */
    public function test_import_fails_without_angkatan(): void
    {
        $kelas = KelasAsal::create([
            'id' => (string) Str::uuid(),
            'nama_kelas' => 'X C',
            'is_active' => true,
        ]);

        $file = UploadedFile::fake()->create('Leger.xlsx', 10, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $response = $this->actingAs($this->admin, 'web')->postJson('/leger/import', [
            'file' => $file,
            'kelas_asal_id' => $kelas->id,
            // angkatan tidak diisi
        ]);

        $response->assertStatus(422)
            ->assertJson(['success' => false, 'message' => 'Validasi gagal.'])
            ->assertJsonStructure(['errors' => ['angkatan']]);
    }

    /**
     * Test: Gagal jika kelas_asal_id tidak diisi.
     */
    public function test_import_fails_without_kelas_asal_id(): void
    {
        $file = UploadedFile::fake()->create('Leger.xlsx', 10, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $response = $this->actingAs($this->admin, 'web')->postJson('/leger/import', [
            'file' => $file,
            'angkatan' => '2024/2025',
            // kelas_asal_id tidak diisi
        ]);

        $response->assertStatus(422)
            ->assertJson(['success' => false, 'message' => 'Validasi gagal.'])
            ->assertJsonStructure(['errors' => ['kelas_asal_id']]);
    }

    /**
     * Test 5: Tolak upload jika nama_kelas + angkatan sudah ada di database (HTTP 409).
     */
    public function test_import_rejected_when_kelas_and_angkatan_already_exist(): void
    {
        Queue::fake();

        $kelas = KelasAsal::create([
            'id' => (string) Str::uuid(),
            'nama_kelas' => 'X A',
            'is_active' => true,
        ]);

        // Buat riwayat upload yang sudah selesai untuk kelas + angkatan yang sama (format 4 digit)
        RiwayatUploadLeger::create([
            'id' => (string) Str::uuid(),
            'kelas_asal_id' => $kelas->id,
            'nama_kelas' => 'X A',
            'angkatan' => '2024',
            'file_name' => 'Leger_lama.xlsx',
            'file_path' => '/tmp/Leger_lama.xlsx',
            'jumlah_siswa' => 30,
            'status' => 'completed',
        ]);

        $file = UploadedFile::fake()->create('Leger_baru.xlsx', 10, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $response = $this->actingAs($this->admin, 'web')->postJson('/leger/import', [
            'file' => $file,
            'kelas_asal_id' => $kelas->id,
            'angkatan' => '2024/2025',
        ]);

        $response->assertStatus(409)
            ->assertJson([
                'success' => false,
            ])
            ->assertJsonFragment(['message' => "File Leger untuk Kelas 'X A' Angkatan '2024' sudah pernah diunggah (Leger_lama.xlsx). Satu kelas dan angkatan hanya diizinkan 1 file Excel."]);

        Queue::assertNotPushed(ProcessLegerImportJob::class);
    }

    /**
     * Test 6: Dapat mengunduh file XLSX Leger yang tersimpan di server.
     */
    public function test_can_download_uploaded_leger_file(): void
    {
        $filename = 'test_download_sample.xlsx';
        $path = storage_path('app/public/leger_imports/'.$filename);
        if (! file_exists(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }
        file_put_contents($path, 'dummy excel content');

        $response = $this->actingAs($this->admin, 'web')->get('/leger/download/'.$filename);

        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        @unlink($path);
    }

    /** Request browser non-JSON redirect setelah import */
    public function test_browser_import_redirects_back_with_success_flash(): void
    {
        Queue::fake();

        $kelas = KelasAsal::create([
            'id' => (string) Str::uuid(),
            'nama_kelas' => 'X B',
            'is_active' => true,
        ]);

        $file = UploadedFile::fake()->create('Leger_B.xlsx', 10, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $response = $this->actingAs($this->admin, 'web')
            ->from('/leger/history')
            ->post('/leger/import', [
                'file' => $file,
                'kelas_asal_id' => $kelas->id,
                'angkatan' => '2024/2025',
            ]);

        $response->assertRedirect('/leger/history');
        $response->assertSessionHas('success', 'File XLSX Leger berhasil diterima dan sedang diproses di background queue (Asynchronous).');
        Queue::assertPushed(ProcessLegerImportJob::class);
    }
    public function test_browser_import_duplicate_returns_error_flash_instead_of_error_page(): void
    {
        $kelas = KelasAsal::create([
            'id' => (string) Str::uuid(),
            'nama_kelas' => 'X D',
            'is_active' => true,
        ]);

        RiwayatUploadLeger::create([
            'id' => (string) Str::uuid(),
            'kelas_asal_id' => $kelas->id,
            'nama_kelas' => 'X D',
            'angkatan' => '2024',
            'file_name' => 'Leger_lama.xlsx',
            'file_path' => '/tmp/Leger_lama.xlsx',
            'jumlah_siswa' => 30,
            'status' => 'completed',
        ]);

        $response = $this->actingAs($this->admin, 'web')
            ->from('/admin/siswa')
            ->post('/leger/import', [
                'file' => UploadedFile::fake()->create('Leger_baru.xlsx', 10, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'),
                'kelas_asal_id' => $kelas->id,
                'angkatan' => '2024/2025',
            ]);

        $response->assertRedirect('/admin/siswa')
            ->assertSessionHas('error', "File Leger untuk Kelas 'X D' Angkatan '2024' sudah pernah diunggah. Satu kelas dan angkatan hanya diizinkan 1 file Excel.");
    }

    /**
     * Test 7: Upload ulang dengan append_new_subjects hanya menambahkan mata pelajaran baru tanpa menimpa nilai lama.
     */
    public function test_append_new_subjects_only_adds_new_subjects_without_overwriting_existing_grades(): void
    {
        $kelas = KelasAsal::create([
            'id' => (string) Str::uuid(),
            'nama_kelas' => 'X E',
            'is_active' => true,
        ]);

        $file1Path = $this->createMinimalLegerXlsx(
            '2026/2027',
            'GANJIL',
            'X E',
            ['E' => 'B.IND', 'F' => 'MTK-U'],
            [
                ['no' => 1, 'nama' => 'Budi Santoso', 'nisn' => '0099887766', 'nis' => '1001', 'grades' => ['E' => 80, 'F' => 90], 'sakit' => 2, 'izin' => 1, 'alpa' => 0],
            ]
        );

        $upload1 = new UploadedFile($file1Path, 'leger_awal.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

        $res1 = $this->actingAs($this->admin, 'web')
            ->postJson('/leger/import', [
                'file' => $upload1,
                'kelas_asal_id' => $kelas->id,
                'angkatan' => '2026/2027',
                'sync' => true,
            ]);

        $res1->assertStatus(200)->assertJson(['success' => true]);

        // Upload ke-2 dengan data lama diubah (B.IND=50, MTK-U=60) + 2 mapel baru (FISIKA=95, KIMIA=85)
        $file2Path = $this->createMinimalLegerXlsx(
            '2026/2027',
            'GANJIL',
            'X E',
            ['E' => 'B.IND', 'F' => 'MTK-U', 'G' => 'FISIKA', 'H' => 'KIMIA'],
            [
                ['no' => 1, 'nama' => 'Budi Santoso', 'nisn' => '0099887766', 'nis' => '1001', 'grades' => ['E' => 50, 'F' => 60, 'G' => 95, 'H' => 85], 'sakit' => 9, 'izin' => 9, 'alpa' => 9],
            ]
        );

        $upload2 = new UploadedFile($file2Path, 'leger_tambahan.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

        $res2 = $this->actingAs($this->admin, 'web')
            ->postJson('/leger/import', [
                'file' => $upload2,
                'kelas_asal_id' => $kelas->id,
                'angkatan' => '2026/2027',
                'sync' => true,
                'append_new_subjects' => true,
            ]);

        $res2->assertStatus(200)
            ->assertJson([
                'success' => true,
                'summary' => [
                    'mode' => 'append_new_subjects',
                    'added_new_subjects' => 2,
                ],
            ]);

        $siswa = \App\Models\Siswa::where('nisn', '0099887766')->firstOrFail();
        $leger = \App\Models\NilaiLegerSiswa::where('siswa_id', $siswa->id)->firstOrFail();

        // Nilai lama tidak tertimpa, nilai baru ditambahkan
        $this->assertEquals([
            'B.IND' => 80,
            'MTK-U' => 90,
            'FISIKA' => 95,
            'KIMIA' => 85,
        ], $leger->nilai_json);

        // Rata-rata dihitung ulang dari gabungan nilai lama + baru: (80+90+95+85)/4 = 87.5
        $this->assertEquals(87.5, (float) $leger->rata_keseluruhan);
        $this->assertEquals(85.0, (float) $leger->rata_6_mapel);

        // Ketidakhadiran tetap data awal (tidak tertimpa)
        $absensi = \App\Models\Ketidakhadiran::where('siswa_id', $siswa->id)->firstOrFail();
        $this->assertSame(2, (int) $absensi->sakit);
        $this->assertSame(1, (int) $absensi->izin);
        $this->assertSame(0, (int) $absensi->alpa);

        @unlink($file1Path);
        @unlink($file2Path);
    }

    /**
     * Test 8: Mode async dengan append_new_subjects tetap mengantrekan job meski riwayat sudah ada.
     */
    public function test_append_new_subjects_async_dispatches_job_even_when_riwayat_exists(): void
    {
        Queue::fake();

        $kelas = KelasAsal::create([
            'id' => (string) Str::uuid(),
            'nama_kelas' => 'X F',
            'is_active' => true,
        ]);

        RiwayatUploadLeger::create([
            'id' => (string) Str::uuid(),
            'kelas_asal_id' => $kelas->id,
            'nama_kelas' => 'X F',
            'angkatan' => '2026',
            'file_name' => 'Leger_lama.xlsx',
            'file_path' => '/tmp/Leger_lama.xlsx',
            'jumlah_siswa' => 30,
            'status' => 'completed',
        ]);

        $response = $this->actingAs($this->admin, 'web')
            ->postJson('/leger/import', [
                'file' => UploadedFile::fake()->create('Leger_tambahan.xlsx', 10, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'),
                'kelas_asal_id' => $kelas->id,
                'angkatan' => '2026/2027',
                'append_new_subjects' => true,
            ]);

        $response->assertStatus(202)->assertJson(['success' => true, 'status' => 'queued']);
        Queue::assertPushed(ProcessLegerImportJob::class);
    }

    /**
     * Helper membuat file XLSX minimal yang valid untuk LegerImportService.
     */
    private function createMinimalLegerXlsx(string $tahunAjaran, string $semester, string $kelas, array $subjects, array $students): string
    {
        $path = tempnam(sys_get_temp_dir(), 'leger_test_').'.xlsx';
        $strings = [];
        $strIdx = function (string $val) use (&$strings): int {
            $pos = array_search($val, $strings, true);
            if ($pos === false) {
                $strings[] = $val;
                $pos = count($strings) - 1;
            }

            return $pos;
        };

        $rowsXml = '';
        $rowsXml .= '<row r="1"><c r="A1" t="s"><v>'.$strIdx("LEGER NILAI RAPOR SISWA TAHUN PELAJARAN {$tahunAjaran} {$semester}").'</v></c></row>';
        $rowsXml .= '<row r="3"><c r="C3" t="s"><v>'.$strIdx(":  {$kelas}").'</v></c></row>';

        $r5 = '';
        foreach ($subjects as $col => $name) {
            $r5 .= '<c r="'.$col.'5" t="s"><v>'.$strIdx($name).'</v></c>';
        }
        $rowsXml .= '<row r="5">'.$r5.'</row>';

        foreach ($students as $i => $s) {
            $r = 8 + $i;
            $cells = '<c r="A'.$r.'"><v>'.$s['no'].'</v></c>';
            $cells .= '<c r="B'.$r.'" t="s"><v>'.$strIdx($s['nama']).'</v></c>';
            $cells .= '<c r="C'.$r.'" t="s"><v>'.$strIdx($s['nisn']).'</v></c>';
            $cells .= '<c r="D'.$r.'" t="s"><v>'.$strIdx($s['nis']).'</v></c>';
            foreach ($s['grades'] as $col => $val) {
                $cells .= '<c r="'.$col.$r.'"><v>'.$val.'</v></c>';
            }
            $cells .= '<c r="Y'.$r.'"><v>'.$s['sakit'].'</v></c>';
            $cells .= '<c r="Z'.$r.'"><v>'.$s['izin'].'</v></c>';
            $cells .= '<c r="AA'.$r.'"><v>'.$s['alpa'].'</v></c>';
            $rowsXml .= '<row r="'.$r.'">'.$cells.'</row>';
        }

        $siXml = '';
        foreach ($strings as $str) {
            $siXml .= '<si><t>'.htmlspecialchars($str, ENT_XML1).'</t></si>';
        }

        $zip = new \ZipArchive;
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Sheet1" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/></Relationships>');
        $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0" encoding="UTF-8"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="'.count($strings).'" uniqueCount="'.count($strings).'">'.$siXml.'</sst>');
        $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.$rowsXml.'</sheetData></worksheet>');
        $zip->close();

        return $path;
    }
}
