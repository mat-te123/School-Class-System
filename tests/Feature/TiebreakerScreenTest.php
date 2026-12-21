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

class TiebreakerScreenTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private PeriodePendaftaran $periode;

    private PaketMenuPilihan $paket;

    private MasterMataPelajaran $mapelUtama;

    private MasterMataPelajaran $mapelFisika;

    private MasterMataPelajaran $mapelKimia;

    private Siswa $siswaA;

    private Siswa $siswaB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin']);

        $this->periode = PeriodePendaftaran::create([
            'nama_periode' => 'Periode Tiebreaker 2026',
            'tahun_ajaran' => '2026/2027',
            'max_pilihan_siswa' => 1,
            'tanggal_buka' => now()->subDays(5),
            'tanggal_tutup' => now()->addDays(5),
            'is_active' => true,
            'is_hasil_final' => false,
        ]);

        // Kuota 1 agar Siswa A dan Siswa B dengan skor utama sama memperebutkan 1 slot
        $this->paket = PaketMenuPilihan::create([
            'id' => (string) Str::uuid(),
            'periode_id' => $this->periode->id,
            'nama_menu' => 'IPA Unggulan',
            'rumpun' => 'eksakta',
            'kuota_kapasitas' => 1,
            'is_active' => true,
        ]);

        $this->mapelUtama = MasterMataPelajaran::create([
            'id' => (string) Str::uuid(),
            'kode_mapel' => 'MAT',
            'nama_mapel' => 'Matematika',
            'is_active' => true,
            'is_tiebreaker_default' => false,
        ]);

        $this->mapelFisika = MasterMataPelajaran::create([
            'id' => (string) Str::uuid(),
            'kode_mapel' => 'FIS',
            'nama_mapel' => 'Fisika',
            'is_active' => true,
            'is_tiebreaker_default' => true,
        ]);

        $this->mapelKimia = MasterMataPelajaran::create([
            'id' => (string) Str::uuid(),
            'kode_mapel' => 'KIM',
            'nama_mapel' => 'Kimia',
            'is_active' => true,
            'is_tiebreaker_default' => false,
        ]);

        KriteriaBobotMenu::create([
            'paket_menu_pilihan_id' => $this->paket->id,
            'master_mata_pelajaran_id' => $this->mapelUtama->id,
            'bobot_persen' => 100,
        ]);

        $this->siswaA = Siswa::factory()->create(['nama_lengkap' => 'Andi Tie']);
        $this->siswaB = Siswa::factory()->create(['nama_lengkap' => 'Budi Tie']);

        // Kedua siswa punya nilai Matematika = 90 (skor_penempatan sama = 90)
        // Siswa A unggul di Fisika (95 vs 80), Siswa B unggul di Kimia (98 vs 75)
        NilaiLegerSiswa::create([
            'id' => (string) Str::uuid(),
            'siswa_id' => $this->siswaA->id,
            'tahun_ajaran' => '2026/2027',
            'semester' => '1',
            'rata_6_mapel' => 88.0,
            'rata_keseluruhan' => 88.0,
            'nilai_json' => [
                'Matematika' => 90,
                'Fisika' => 95,
                'Kimia' => 75,
            ],
        ]);

        NilaiLegerSiswa::create([
            'id' => (string) Str::uuid(),
            'siswa_id' => $this->siswaB->id,
            'tahun_ajaran' => '2026/2027',
            'semester' => '1',
            'rata_6_mapel' => 88.0,
            'rata_keseluruhan' => 88.0,
            'nilai_json' => [
                'Matematika' => 90,
                'Fisika' => 80,
                'Kimia' => 98,
            ],
        ]);

        foreach ([$this->siswaA, $this->siswaB] as $idx => $siswa) {
            $pendaftaran = PendaftaranPilihan::create([
                'id' => (string) Str::uuid(),
                'siswa_id' => $siswa->id,
                'periode_pendaftaran_id' => $this->periode->id,
                'tanggal_submit' => now()->subHours(2 - $idx),
            ]);

            DetailPendaftaranPilihan::create([
                'id' => (string) Str::uuid(),
                'pendaftaran_pilihan_id' => $pendaftaran->id,
                'paket_menu_pilihan_id' => $this->paket->id,
                'urutan_pilihan' => 1,
            ]);
        }

        app(PenjurusanPlacementService::class)->calculatePlacement($this->periode->id);
    }

    public function test_admin_can_view_tiebreaker_screen_and_detects_borderline_tie_case(): void
    {
        $jsonResponse = $this->actingAs($this->admin, 'web')
            ->getJson(route('admin.hasil-penjurusan.tiebreaker', ['periode_id' => $this->periode->id]));

        $jsonResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data.tie_cases')
            ->assertJsonPath('data.tie_cases.0.cutoff_score', 90)
            ->assertJsonCount(2, 'data.tie_cases.0.candidates')
            ->assertJsonPath('data.tie_cases.0.candidates.0.siswa_id', $this->siswaA->id)
            ->assertJsonPath('data.tie_cases.0.candidates.0.tiebreaker_score', 95)
            ->assertJsonPath('data.tie_cases.0.candidates.0.status_saat_ini', 'lolos')
            ->assertJsonPath('data.tie_cases.0.candidates.1.siswa_id', $this->siswaB->id)
            ->assertJsonPath('data.tie_cases.0.candidates.1.tiebreaker_score', 80)
            ->assertJsonPath('data.tie_cases.0.candidates.1.status_saat_ini', 'tergeser');

        $this->assertDatabaseHas('hasil_seleksi', [
            'siswa_id' => $this->siswaA->id,
            'paket_menu_pilihan_id' => $this->paket->id,
            'is_tie_case' => true,
        ]);
    }

    public function test_admin_can_manually_resolve_tie_case_when_not_locked(): void
    {
        // Awalnya Siswa A lolos, Siswa B tergeser
        $response = $this->actingAs($this->admin, 'web')
            ->postJson(route('admin.hasil-penjurusan.tiebreaker.resolve'), [
                'periode_id' => $this->periode->id,
                'paket_id' => $this->paket->id,
                'winner_siswa_id' => $this->siswaB->id,
                'loser_siswa_id' => $this->siswaA->id,
                'catatan_perubahan' => 'Siswa B memiliki prestasi olimpiade Kimia.',
            ]);

        $response->assertOk()->assertJsonPath('success', true);

        $this->assertDatabaseHas('hasil_seleksi', [
            'siswa_id' => $this->siswaB->id,
            'paket_menu_pilihan_id' => $this->paket->id,
            'is_manual_override' => true,
            'is_tie_case' => true,
        ]);

        $this->assertDatabaseHas('hasil_seleksi', [
            'siswa_id' => $this->siswaA->id,
            'paket_menu_pilihan_id' => null,
            'is_manual_override' => true,
        ]);
    }

    public function test_tiebreaker_modifications_are_blocked_when_hasil_is_final(): void
    {
        $this->periode->update(['is_hasil_final' => true]);

        $this->actingAs($this->admin, 'web')
            ->postJson(route('admin.hasil-penjurusan.tiebreaker.resolve'), [
                'periode_id' => $this->periode->id,
                'paket_id' => $this->paket->id,
                'winner_siswa_id' => $this->siswaB->id,
                'loser_siswa_id' => $this->siswaA->id,
                'catatan_perubahan' => 'Coba ubah saat final.',
            ])
            ->assertStatus(422);
    }

    public function test_siswa_cannot_access_tiebreaker_screen(): void
    {
        $this->actingAs($this->siswaA, 'siswa')
            ->get(route('admin.hasil-penjurusan.tiebreaker', ['periode_id' => $this->periode->id]))
            ->assertRedirect(route('login'));
    }

    public function test_admin_can_view_and_update_tiebreaker_priority_on_kelas_detail_page(): void
    {
        $this->actingAs($this->admin, 'web')
            ->get(route('paket-menu.show', ['identifier' => $this->paket->id]))
            ->assertOk()
            ->assertSee('Kasus Nilai Sama di Batas Kuota');

        // Ubah nilai prioritas kelas menjadi Kimia (Siswa B = 98 vs Siswa A = 75)
        $this->actingAs($this->admin, 'web')
            ->put(route('paket-menu.tiebreaker.save', ['paket' => $this->paket->id]), [
                'mapel_ids' => [$this->mapelKimia->id],
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('hasil_seleksi', [
            'siswa_id' => $this->siswaB->id,
            'paket_menu_pilihan_id' => $this->paket->id,
            'is_tie_case' => true,
        ]);

        // Reset kembali ke default (Fisika is_tiebreaker_default -> Siswa A menang lagi)
        $this->actingAs($this->admin, 'web')
            ->put(route('paket-menu.tiebreaker.save', ['paket' => $this->paket->id]), [
                'reset_to_default' => 1,
            ])
            ->assertRedirect();

        $this->assertNull($this->paket->fresh()->tiebreaker_rules);
        $this->assertDatabaseHas('hasil_seleksi', [
            'siswa_id' => $this->siswaA->id,
            'paket_menu_pilihan_id' => $this->paket->id,
        ]);
    }
}
