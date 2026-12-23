<?php

namespace App\View\Components;

use App\Models\DetailNilaiSiswa;
use App\Models\NilaiLegerSiswa;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\View\Component;

class NilaiSiswaProfile extends Component
{
    public Collection $nilaiData_ganjil;

    public Collection $nilaiData_genap;

    public ?float $rata_rata_ganjil;

    public ?float $rata_rata_genap;

    /**
     * Create a new component instance.
     */
    public function __construct(public string $siswaId)
    {
        // 1. Ambil header leger Ganjil & Genap (id & rata_keseluruhan saja)
        $leger = NilaiLegerSiswa::where('siswa_id', $siswaId)
            ->select('id', 'semester', 'rata_keseluruhan')
            ->get()
            ->keyBy('semester');

        $ganjilLeger = $leger->get('Ganjil');
        $genapLeger = $leger->get('Genap');

        // 2. Ambil semua detail nilai per mapel dalam 1 query, lalu kelompokkan per leger_id
        $detailsByLeger = DetailNilaiSiswa::with('mataPelajaran:id,kode_mapel,nama_mapel')
            ->whereIn('nilai_leger_siswa_id', $leger->pluck('id'))
            ->get()
            ->groupBy('nilai_leger_siswa_id');

        $this->nilaiData_ganjil = $ganjilLeger
            ? $detailsByLeger->get($ganjilLeger->id, collect())
            : collect();

        $this->nilaiData_genap = $genapLeger
            ? $detailsByLeger->get($genapLeger->id, collect())
            : collect();

        $this->rata_rata_ganjil = $ganjilLeger?->rata_keseluruhan;
        $this->rata_rata_genap = $genapLeger?->rata_keseluruhan;
    }

    /**
     * Get the view / contents that represent the component.
     */
    public function render(): View|Closure|string
    {
        return view('components.nilai-siswa-profile');
    }
}
