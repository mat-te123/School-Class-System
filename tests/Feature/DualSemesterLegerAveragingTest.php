<?php

namespace Tests\Feature;

use App\Models\DetailPendaftaranPilihan;
use App\Models\HasilSeleksi;
use App\Models\KelasAsal;
use App\Models\KriteriaBobotMenu;
use App\Models\MasterMataPelajaran;
use App\Models\NilaiLegerSiswa;
use App\Models\PaketMenuPilihan;
use App\Models\PendaftaranPilihan;
use App\Models\PeriodePendaftaran;
use App\Models\RiwayatUploadLeger;
use App\Models\Siswa;
use App\Models\User;
use App\Services\PenjurusanPlacementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

class DualSemesterLegerAveragingTest extends TestCase
{
    use RefreshDatabase;

    public function test_dual_semester_upload_and_averaged_placement_score(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $kelas = KelasAsal::create([
            'id' => (string) Str::uuid(),
            'nama_kelas' => 'X A',
            'tingkat' => 'X',
            'is_active' => true,
        ]);

        $ganjilPath = $this->createMinimalLegerXlsx('2025/2026', 'GANJIL', 'X A', [
            ['nisn' => '1234567890', 'nama' => 'Siti Aisyah', 'nis' => '1001', 'scores' => ['E' => 80, 'F' => 90]],
        ]);
        $genapPath = $this->createMinimalLegerXlsx('2025/2026', 'GENAP', 'X A', [
            ['nisn' => '1234567890', 'nama' => 'Siti Aisyah', 'nis' => '1001', 'scores' => ['E' => 90, 'F' => 70]],
        ]);

        $response = $this->actingAs($admin, 'web')->post('/leger/import', [
            'kelas_asal_id' => $kelas->id,
            'angkatan' => '2025',
            'sync' => '1',
            'excel_file_ganjil' => new UploadedFile($ganjilPath, 'leger_ganjil.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            'excel_file_genap' => new UploadedFile($genapPath, 'leger_genap.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('success');

        $siswa = Siswa::where('nisn', '1234567890')->firstOrFail();
        $this->assertEquals(2, NilaiLegerSiswa::where('siswa_id', $siswa->id)->count());
        $this->assertEquals(2, RiwayatUploadLeger::where('kelas_asal_id', $kelas->id)->where('angkatan', '2025')->count());

        $periode = PeriodePendaftaran::create([
            'nama_periode' => 'Penjurusan 2025/2026',
            'tahun_ajaran' => '2025/2026',
            'max_pilihan_siswa' => 1,
            'tanggal_buka' => now()->subDay(),
            'tanggal_tutup' => now()->addDay(),
            'is_active' => true,
        ]);

        $paket = PaketMenuPilihan::create([
            'id' => (string) Str::uuid(),
            'periode_id' => $periode->id,
            'nama_menu' => 'IPA 1',
            'rumpun' => 'eksakta',
            'kuota_kapasitas' => 30,
            'is_active' => true,
        ]);

        $mtk = MasterMataPelajaran::where('nama_mapel', 'MTK-U')->firstOrFail();
        $ipa = MasterMataPelajaran::where('nama_mapel', 'IPA')->firstOrFail();

        // Bobot: MTK-U 60% (avg (80+90)/2 = 85), IPA 40% (avg (90+70)/2 = 80)
        // Expected score: 85 * 0.6 + 80 * 0.4 = 51 + 32 = 83.00
        KriteriaBobotMenu::create([
            'paket_menu_pilihan_id' => $paket->id,
            'master_mata_pelajaran_id' => $mtk->id,
            'bobot_persen' => 60,
        ]);
        KriteriaBobotMenu::create([
            'paket_menu_pilihan_id' => $paket->id,
            'master_mata_pelajaran_id' => $ipa->id,
            'bobot_persen' => 40,
        ]);

        $pendaftaran = PendaftaranPilihan::create([
            'id' => (string) Str::uuid(),
            'siswa_id' => $siswa->id,
            'periode_pendaftaran_id' => $periode->id,
            'tanggal_submit' => now(),
        ]);

        DetailPendaftaranPilihan::create([
            'id' => (string) Str::uuid(),
            'pendaftaran_pilihan_id' => $pendaftaran->id,
            'paket_menu_pilihan_id' => $paket->id,
            'urutan_pilihan' => 1,
        ]);

        app(PenjurusanPlacementService::class)->calculatePlacement($periode->id);

        $hasil = HasilSeleksi::where('periode_pendaftaran_id', $periode->id)
            ->where('siswa_id', $siswa->id)
            ->firstOrFail();

        $this->assertEquals(83.00, (float) $hasil->skor_penempatan);

        @unlink($ganjilPath);
        @unlink($genapPath);
    }

    private function createMinimalLegerXlsx(string $tahunAjaran, string $semester, string $kelas, array $students): string
    {
        $path = sys_get_temp_dir().'/leger_test_'.Str::uuid().'.xlsx';
        $strings = [];
        $addStr = function (string $val) use (&$strings): int {
            $idx = array_search($val, $strings, true);
            if ($idx !== false) {
                return $idx;
            }
            $strings[] = $val;

            return count($strings) - 1;
        };

        $titleIdx = $addStr("LEGER NILAI TAHUN PELAJARAN {$tahunAjaran} {$semester}");
        $kelasIdx = $addStr($kelas);
        $mtkIdx = $addStr('MTK-U');
        $ipaIdx = $addStr('IPA');

        $rowsXml = '';
        $rowsXml .= "<row r=\"1\"><c r=\"A1\" t=\"s\"><v>{$titleIdx}</v></c></row>";
        $rowsXml .= "<row r=\"3\"><c r=\"C3\" t=\"s\"><v>{$kelasIdx}</v></c></row>";
        $rowsXml .= "<row r=\"5\"><c r=\"E5\" t=\"s\"><v>{$mtkIdx}</v></c><c r=\"F5\" t=\"s\"><v>{$ipaIdx}</v></c></row>";

        $rowNum = 8;
        foreach ($students as $st) {
            $namaIdx = $addStr($st['nama']);
            $nisnIdx = $addStr($st['nisn']);
            $nisIdx = $addStr($st['nis']);
            $cells = "<c r=\"B{$rowNum}\" t=\"s\"><v>{$namaIdx}</v></c>";
            $cells .= "<c r=\"C{$rowNum}\" t=\"s\"><v>{$nisnIdx}</v></c>";
            $cells .= "<c r=\"D{$rowNum}\" t=\"s\"><v>{$nisIdx}</v></c>";
            foreach ($st['scores'] as $col => $score) {
                $cells .= "<c r=\"{$col}{$rowNum}\"><v>{$score}</v></c>";
            }
            $rowsXml .= "<row r=\"{$rowNum}\">{$cells}</row>";
            $rowNum++;
        }

        $siXml = '';
        foreach ($strings as $s) {
            $escaped = htmlspecialchars($s, ENT_XML1);
            $siXml .= "<si><t>{$escaped}</t></si>";
        }

        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/></Types>');
        $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0" encoding="UTF-8"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'.$siXml.'</sst>');
        $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.$rowsXml.'</sheetData></worksheet>');
        $zip->close();

        return $path;
    }
}
