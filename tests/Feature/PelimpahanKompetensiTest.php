<?php

namespace Tests\Feature;

use App\Models\DetailPendaftaranPilihan;
use App\Models\HasilSeleksi;
use App\Models\KriteriaBobotMenu;
use App\Models\MasterMataPelajaran;
use App\Models\NilaiLegerSiswa;
use App\Models\PaketMenuPilihan;
use App\Models\PendaftaranPilihan;
use App\Models\PeriodePendaftaran;
use App\Models\Siswa;
use App\Models\User;
use App\Services\PenjurusanPlacementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PelimpahanKompetensiTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private PeriodePendaftaran $periode;

    private MasterMataPelajaran $mapelMat;

    private MasterMataPelajaran $mapelBio;

    private MasterMataPelajaran $mapelSos;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::create([
            'id' => (string) Str::uuid(),
            'username' => 'admin_pelimpahan',
            'email' => 'admin.pelimpahan@test.com',
            'password' => bcrypt('password'),
            'nama_lengkap' => 'Admin Pelimpahan',
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->periode = PeriodePendaftaran::create([
            'id' => (string) Str::uuid(),
            'nama_periode' => 'Periode Uji Pelimpahan',
            'tahun_ajaran' => '2026/2027',
            'gelombang' => 1,
            'tanggal_buka' => now()->subDays(5),
            'tanggal_tutup' => now()->addDays(5),
            'is_active' => true,
            'max_pilihan_siswa' => 3,
        ]);

        $this->mapelMat = MasterMataPelajaran::create([
            'id' => (string) Str::uuid(),
            'kode_mapel' => 'MAT',
            'nama_mapel' => 'Matematika',
            'kelompok_mapel' => 'umum',
            'is_tiebreaker_default' => true,
        ]);

        $this->mapelBio = MasterMataPelajaran::create([
            'id' => (string) Str::uuid(),
            'kode_mapel' => 'BIO',
            'nama_mapel' => 'Biologi',
            'kelompok_mapel' => 'pilihan',
            'is_tiebreaker_default' => false,
        ]);

        $this->mapelSos = MasterMataPelajaran::create([
            'id' => (string) Str::uuid(),
            'kode_mapel' => 'SOS',
            'nama_mapel' => 'Sosiologi',
            'kelompok_mapel' => 'pilihan',
            'is_tiebreaker_default' => false,
        ]);
    }

    private function createPaket(string $nama, string $rumpun, int $kuota, array $bobotMapels = []): PaketMenuPilihan
    {
        $paket = PaketMenuPilihan::create([
            'id' => (string) Str::uuid(),
            'nama_menu' => $nama,
            'rumpun' => $rumpun,
            'kuota_kapasitas' => $kuota,
            'periode_id' => $this->periode->id,
            'is_active' => true,
        ]);

        foreach ($bobotMapels as $mapelId => $persen) {
            KriteriaBobotMenu::create([
                'id' => (string) Str::uuid(),
                'paket_menu_pilihan_id' => $paket->id,
                'master_mata_pelajaran_id' => $mapelId,
                'bobot_persen' => $persen,
            ]);
        }

        return $paket;
    }

    private function createStudentWithChoices(string $nama, array $nilaiJson, float $rata6, array $paketIds, int $submitOffsetMinutes = 0): Siswa
    {
        $siswa = Siswa::create([
            'id' => (string) Str::uuid(),
            'nis' => (string) random_int(10000, 99999),
            'nisn' => (string) random_int(1000000000, 9999999999),
            'nama_lengkap' => $nama,
            'angkatan' => 2026,
            'jenis_kelamin' => 'L',
        ]);

        if (! empty($nilaiJson)) {
            NilaiLegerSiswa::create([
                'id' => (string) Str::uuid(),
                'siswa_id' => $siswa->id,
                'tahun_ajaran' => '2026/2027',
                'semester' => 'Ganjil',
                'nilai_json' => $nilaiJson,
                'rata_6_mapel' => $rata6,
                'rata_keseluruhan' => $rata6,
            ]);
        }

        $pendaftaran = PendaftaranPilihan::create([
            'id' => (string) Str::uuid(),
            'siswa_id' => $siswa->id,
            'periode_pendaftaran_id' => $this->periode->id,
            'tanggal_submit' => now()->addMinutes($submitOffsetMinutes),
        ]);

        foreach (array_values($paketIds) as $idx => $paketId) {
            DetailPendaftaranPilihan::create([
                'id' => (string) Str::uuid(),
                'pendaftaran_pilihan_id' => $pendaftaran->id,
                'paket_menu_pilihan_id' => $paketId,
                'urutan_pilihan' => $idx + 1,
            ]);
        }

        return $siswa;
    }

    public function test_unplaced_student_gets_best_matching_alternative_class_via_pelimpahan(): void
    {
        $paketA = $this->createPaket('Kelas A', 'eksakta', 1, [$this->mapelMat->id => 100]);
        $paketB = $this->createPaket('Kelas B', 'eksakta', 1, [$this->mapelBio->id => 100]);
        $paketC = $this->createPaket('Kelas C', 'sosial', 2, [$this->mapelSos->id => 100]);

        // Siswa 1 wins Kelas A
        $siswa1 = $this->createStudentWithChoices('Siswa Unggul', ['Matematika' => 95, 'Biologi' => 60, 'Sosiologi' => 60], 80, [$paketA->id]);
        // Siswa 2 fails Kelas A (only choice), has high Sosiologi -> should be placed in Kelas C (not Kelas B)
        $siswa2 = $this->createStudentWithChoices('Siswa Terlempar', ['Matematika' => 70, 'Biologi' => 65, 'Sosiologi' => 92], 76, [$paketA->id]);

        $service = app(PenjurusanPlacementService::class);
        $res = $service->calculatePlacement($this->periode->id);

        $this->assertTrue($res['success']);
        $this->assertSame(1, $res['placed_reguler']);
        $this->assertSame(1, $res['placed_pelimpahan']);

        $hasil1 = HasilSeleksi::where('siswa_id', $siswa1->id)->firstOrFail();
        $this->assertSame($paketA->id, $hasil1->paket_menu_pilihan_id);
        $this->assertSame('Pilihan 1', $hasil1->mekanisme);

        $hasil2 = HasilSeleksi::where('siswa_id', $siswa2->id)->firstOrFail();
        $this->assertSame($paketC->id, $hasil2->paket_menu_pilihan_id);
        $this->assertNull($hasil2->pilihan_ke_diterima);
        $this->assertSame('Pelimpahan Kompetensi', $hasil2->mekanisme);
        $this->assertEquals(92.0, (float) $hasil2->skor_penempatan);
        $logs = is_array($hasil2->riwayat_proses) ? $hasil2->riwayat_proses : json_decode($hasil2->riwayat_proses, true);
        $this->assertStringContainsString('Pelimpahan Kompetensi', implode(' ', $logs));
    }

    public function test_pelimpahan_falls_back_to_next_ranked_class_when_top_alternative_is_full_and_uses_tiebreaker(): void
    {
        $paketUtama = $this->createPaket('Kelas Utama', 'eksakta', 1, [$this->mapelMat->id => 100]);
        $paketBio = $this->createPaket('Kelas Bio', 'eksakta', 1, [$this->mapelBio->id => 100]);
        $paketSos = $this->createPaket('Kelas Sos', 'sosial', 2, [$this->mapelSos->id => 100]);

        $this->createStudentWithChoices('Juara Utama', ['Matematika' => 98, 'Biologi' => 50, 'Sosiologi' => 50], 85, [$paketUtama->id]);

        // Dua siswa gagal di Kelas Utama dan sama-sama skor Biologi 90,
        // tapi Siswa A punya Matematika (tiebreaker default) lebih tinggi -> menang Kelas Bio, Siswa B ke Kelas Sos
        $siswaA = $this->createStudentWithChoices('Siswa A', ['Matematika' => 88, 'Biologi' => 90, 'Sosiologi' => 80], 85, [$paketUtama->id], 2);
        $siswaB = $this->createStudentWithChoices('Siswa B', ['Matematika' => 75, 'Biologi' => 90, 'Sosiologi' => 82], 80, [$paketUtama->id], 1);

        $res = app(PenjurusanPlacementService::class)->calculatePlacement($this->periode->id);
        $this->assertSame(2, $res['placed_pelimpahan']);

        $hasilA = HasilSeleksi::where('siswa_id', $siswaA->id)->firstOrFail();
        $hasilB = HasilSeleksi::where('siswa_id', $siswaB->id)->firstOrFail();

        $this->assertSame($paketBio->id, $hasilA->paket_menu_pilihan_id);
        $this->assertTrue((bool) $hasilA->is_tie_case);
        $this->assertSame($paketSos->id, $hasilB->paket_menu_pilihan_id);
        $this->assertSame('Pelimpahan Kompetensi', $hasilB->mekanisme);
    }

    public function test_all_classes_full_keeps_kuota_penuh_status(): void
    {
        $paketA = $this->createPaket('Kelas A', 'eksakta', 1, [$this->mapelMat->id => 100]);
        $this->createStudentWithChoices('Juara', ['Matematika' => 95], 95, [$paketA->id]);
        $terlempar = $this->createStudentWithChoices('Terlempar', ['Matematika' => 60], 60, [$paketA->id]);

        $res = app(PenjurusanPlacementService::class)->calculatePlacement($this->periode->id);

        $this->assertSame(1, $res['kuota_penuh']);
        $hasil = HasilSeleksi::where('siswa_id', $terlempar->id)->firstOrFail();
        $this->assertNull($hasil->paket_menu_pilihan_id);
        $this->assertSame('Kuota Penuh', $hasil->mekanisme);
    }

    public function test_incomplete_scores_or_weights_still_places_automatically_via_pelimpahan(): void
    {
        $paketA = $this->createPaket('Kelas A', 'eksakta', 1, [$this->mapelMat->id => 100]);
        $paketBio = $this->createPaket('Kelas Bio', 'eksakta', 2, [$this->mapelBio->id => 100]);

        $this->createStudentWithChoices('Juara', ['Matematika' => 95, 'Biologi' => 80], 88, [$paketA->id]);
        // Siswa 2 tidak memiliki nilai Biologi -> tetap dilimpahkan otomatis tanpa menunggu verifikasi guru
        $incomplete = $this->createStudentWithChoices('Incomplete', ['Matematika' => 70], 70, [$paketA->id]);

        $res = app(PenjurusanPlacementService::class)->calculatePlacement($this->periode->id);
        $this->assertSame(1, $res['placed_pelimpahan']);
        $this->assertSame(0, $res['perlu_verifikasi']);

        $hasil = HasilSeleksi::where('siswa_id', $incomplete->id)->firstOrFail();
        $this->assertSame($paketBio->id, $hasil->paket_menu_pilihan_id);
        $this->assertSame('Pelimpahan Kompetensi', $hasil->mekanisme);
    }

    public function test_manual_override_is_preserved_and_quota_respected_on_recalculation(): void
    {
        $paketA = $this->createPaket('Kelas A', 'eksakta', 1, [$this->mapelMat->id => 100]);
        $paketB = $this->createPaket('Kelas B', 'eksakta', 1, [$this->mapelBio->id => 100]);

        $siswaManual = $this->createStudentWithChoices('Siswa Manual', ['Matematika' => 50, 'Biologi' => 50], 50, [$paketA->id]);
        $siswaLain = $this->createStudentWithChoices('Siswa Lain', ['Matematika' => 95, 'Biologi' => 90], 92, [$paketA->id]);

        // Admin mengunci Siswa Manual di Kelas B
        HasilSeleksi::create([
            'id' => (string) Str::uuid(),
            'siswa_id' => $siswaManual->id,
            'periode_pendaftaran_id' => $this->periode->id,
            'paket_menu_pilihan_id' => $paketB->id,
            'pilihan_ke_diterima' => 1,
            'rank_pada_pilihan' => 1,
            'skor_penempatan' => 50,
            'rata_6_mapel' => 50,
            'mekanisme' => 'Pelimpahan Kompetensi',
            'is_manual_override' => true,
            'catatan_perubahan' => 'Keputusan rapat',
            'diubah_oleh' => $this->admin->id,
            'tanggal_perubahan' => now(),
            'tanggal_diproses' => now(),
        ]);

        $res = app(PenjurusanPlacementService::class)->calculatePlacement($this->periode->id, [
            'pertahankan_manual' => true,
        ]);

        $this->assertSame(1, $res['preserved_manual']);
        $this->assertSame($paketB->id, HasilSeleksi::where('siswa_id', $siswaManual->id)->value('paket_menu_pilihan_id'));
        $this->assertSame($paketA->id, HasilSeleksi::where('siswa_id', $siswaLain->id)->value('paket_menu_pilihan_id'));
        // Kapasitas kelas B tidak terlampaui (hanya 1 siswa)
        $this->assertSame(1, HasilSeleksi::where('paket_menu_pilihan_id', $paketB->id)->count());
    }

    public function test_simulation_mode_and_filter_endpoint_work_without_mutating_db(): void
    {
        $paketA = $this->createPaket('Kelas A', 'eksakta', 1, [$this->mapelMat->id => 100]);
        $paketB = $this->createPaket('Kelas B', 'sosial', 1, [$this->mapelSos->id => 100]);

        $this->createStudentWithChoices('Siswa 1', ['Matematika' => 95, 'Sosiologi' => 60], 80, [$paketA->id]);
        $this->createStudentWithChoices('Siswa 2', ['Matematika' => 70, 'Sosiologi' => 88], 79, [$paketA->id]);

        // Simulasi tidak menyimpan ke DB
        $this->actingAs($this->admin, 'web')
            ->postJson('/admin/hasil-penjurusan/process', [
                'periode_id' => $this->periode->id,
                'simulasi' => true,
            ])
            ->assertOk()
            ->assertJsonPath('simulasi', true)
            ->assertJsonPath('placed_pelimpahan', 1);

        $this->assertSame(0, HasilSeleksi::where('periode_pendaftaran_id', $this->periode->id)->count());

        // Proses final menyimpan ke DB dan filter mekanisme berfungsi
        $this->postJson('/admin/hasil-penjurusan/process', [
            'periode_id' => $this->periode->id,
            'aktifkan_pelimpahan' => true,
        ])->assertOk();

        $this->getJson('/admin/hasil-penjurusan?periode_id='.$this->periode->id.'&mekanisme=Pelimpahan+Kompetensi')
            ->assertOk()
            ->assertJsonPath('summary.reguler_count', 1)
            ->assertJsonPath('summary.pelimpahan_count', 1)
            ->assertJsonCount(1, 'data.data');
    }
}
