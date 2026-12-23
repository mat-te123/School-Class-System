<?php

namespace App\Http\Controllers;

use App\Models\MasterMataPelajaran;
use App\Models\PaketMenuPilihan;
use App\Models\PeriodePendaftaran;
use App\Models\Siswa;
use Illuminate\Http\Request;

class AdminDashboardController extends Controller
{
    public function index(Request $request)
    {

        $validated = $request->validate([
            'periode_id' => 'nullable|uuid|exists:periode_pendaftaran,id',
        ]);

        $TotalSiswa = Siswa::count();
        $TotalPeriode = PeriodePendaftaran::count();
        $TotalKelas = PaketMenuPilihan::count();
        $TotalMataPelajaran = MasterMataPelajaran::count();

        $Periode = PeriodePendaftaran::query()
            ->when($validated['periode_id'] ?? null,
                function ($query, $periodeId) {
                    return $query->where('id', $periodeId);
                },
                function ($query) {
                    return $query->latest();
                })->first();

        $DaftarPeriode = PeriodePendaftaran::latest()->get();

        return view('auth.dashboard', compact(
            'TotalSiswa',
            'TotalPeriode',
            'TotalKelas',
            'TotalMataPelajaran',
            'Periode',
            'DaftarPeriode'
        ));
    }
}
