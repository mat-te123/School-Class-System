<?php

namespace Tests\Feature;

use App\Models\PeriodePendaftaran;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminDashboardControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_json_request_returns_the_selected_period_details(): void
    {
        $this->actingAs(User::create([
            'id' => (string) Str::uuid(),
            'username' => 'dashboard_admin',
            'password' => bcrypt('password'),
            'role' => 'admin',
            'is_active' => true,
        ]), 'web');

        PeriodePendaftaran::create([
            'id' => (string) Str::uuid(),
            'nama_periode' => 'Periode A',
            'tahun_ajaran' => '2024/2025',
            'tanggal_buka' => now()->subDays(5),
            'tanggal_tutup' => now()->addDays(5),
            'is_active' => false,
            'created_at' => now()->subYear(),
        ]);

        $selectedPeriode = PeriodePendaftaran::create([
            'id' => (string) Str::uuid(),
            'nama_periode' => 'Periode B',
            'tahun_ajaran' => '2025/2026',
            'tanggal_buka' => now()->subDays(2),
            'tanggal_tutup' => now()->addDays(10),
            'is_active' => true,
            'created_at' => now(),
        ]);

        $this->getJson(route('admin-dashboard', ['periode_id' => $selectedPeriode->id]))
            ->assertOk()
            ->assertJson([
                'id' => $selectedPeriode->id,
                'nama_periode' => 'Periode B',
                'tanggal_buka' => $selectedPeriode->tanggal_buka->translatedFormat('d F Y'),
                'tanggal_tutup' => $selectedPeriode->tanggal_tutup->translatedFormat('d F Y'),
                'tahun_ajaran' => '2025/2026',
                'is_active' => true,
            ]);
    }
}
