<?php

namespace App\Http\Controllers;

use App\Models\KelasAsal;
use App\Models\PeriodePendaftaran;
use App\Models\Siswa;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class SiswaController extends Controller
{
    /**
     * Dashboard siswa: mengambil data profil dan periode aktif, kemudian merender view atau response JSON.
     */
    public function dashboard(Request $request): View|JsonResponse|RedirectResponse
    {
        $siswa = Auth::guard('siswa')->user();

        if (! $siswa) {
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthenticated / Akses ditolak.',
                ], 401);
            }

            return redirect()->route('siswa.login.form');
        }

        $siswa->load('kelasAsalRelation');

        $now = now();
        $periodeAktif = PeriodePendaftaran::where('is_active', true)
            ->where('tanggal_buka', '<=', $now)
            ->where('tanggal_tutup', '>=', $now)
            ->first();

        $isperiodeAktif = $periodeAktif !== null;


        $isPertukaranAvailable = $periodeAktif && $periodeAktif->tanggal_mulai_pertukaran != null && $periodeAktif->tanggal_selesai_pertukaran != null;
        $isFinalAndPublished = $periodeAktif && $periodeAktif->status_pengumuman == 'AKTIF' && $periodeAktif->is_hasil_final;
        $pertukaranDate = $isPertukaranAvailable && $isFinalAndPublished && $now->between($periodeAktif->tanggal_mulai_pertukaran, $periodeAktif->tanggal_selesai_pertukaran)
            ? PeriodePendaftaran::whereKey($periodeAktif->getKey())->select('tanggal_mulai_pertukaran', 'tanggal_selesai_pertukaran')->first()
            : null;

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'data' => [
                    'siswa' => $siswa,
                    'Pertukaran_date' => $pertukaranDate,
                    'periode_aktif' => $periodeAktif,
                ],
            ]);
        }

        return view('siswa.dashboard.index', compact('siswa', 'periodeAktif', 'isperiodeAktif', 'pertukaranDate'));
    }

    /**
     * Mendapatkan profil Siswa yang sedang login beserta nilai leger.
     */
    public function profile(Request $request)
    {
        $siswa = Auth::guard('siswa')->user();
        $isSiswaLoggedIn = $siswa !== null;

        if (! $siswa) {
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthenticated / Akses ditolak.',
                ], 401);
            }
            abort(401, 'Unauthenticated / Akses ditolak.');
        }

        $siswa->load([
            'kelasAsalRelation:id,nama_kelas',
            'nilaiLegerSiswa' => fn ($query) => $query
                ->with(['details.mataPelajaran:id,kode_mapel,nama_mapel'])
                ->orderByDesc('tahun_ajaran')
                ->orderByDesc('semester'),
        ]);

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'data' => [
                    'siswa' => $siswa,
                    'nilai' => $siswa->nilaiLegerSiswa,
                ],
            ]);
        }

        return view('siswa.siswa.index', compact('siswa', 'isSiswaLoggedIn'));
    }
    /**
     * Halaman kelola siswa untuk admin, dengan redirect berbasis guard.
     * Siswa diarahkan ke dashboard miliknya; guest ke form login.
     */
    public function adminIndex(Request $request)
    {
        if (Auth::guard('siswa')->check()) {
            return redirect()->route('siswa.dashboard');
        }

        if (! Auth::guard('web')->check()) {
            return redirect()->guest(route('login'));
        }

        return $this->index($request);
    }

    public function index(Request $request)
    {
        $validated = $request->validate([
            'search' => 'nullable|string|max:150',
            'kelas_id' => 'nullable|uuid|exists:kelas_asal,id',
            'kelas_asal_id' => 'nullable|uuid|exists:kelas_asal,id',
            'jenis_kelamin' => 'nullable|in:L,P',
            'angkatan' => 'nullable|string|max:20',
            'tahun_ajaran' => 'nullable|string|max:20',
            'periode_id' => 'nullable|uuid|exists:periode_pendaftaran,id',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $query = Siswa::with('kelasAsalRelation');

        if (! empty($validated['search'])) {
            $search = mb_strtolower(trim($validated['search']));
            $query->where(function ($q) use ($search) {
                $q->whereRaw('LOWER(nama_lengkap) like ?', ["%{$search}%"])
                    ->orWhereRaw('LOWER(nisn) like ?', ["%{$search}%"])
                    ->orWhereRaw('LOWER(nis) like ?', ["%{$search}%"]);
            });
        }

        $kelasId = $validated['kelas_id'] ?? $validated['kelas_asal_id'] ?? null;
        if (! empty($kelasId)) {
            $query->where('kelas_asal_id', $kelasId);
        }

        if (! empty($validated['jenis_kelamin'])) {
            $query->where('jenis_kelamin', $validated['jenis_kelamin']);
        }

        $angkatan = $validated['angkatan'] ?? $validated['tahun_ajaran'] ?? null;
        if ($angkatan && preg_match('/^\d{4}/', trim($angkatan), $matches)) {
            $angkatan = $matches[0];
        }
        if (! empty($angkatan)) {
            $query->where('angkatan', $angkatan);
        }

        if (! empty($validated['periode_id'])) {
            $query->whereHas('pendaftaranPilihan', function ($q) use ($validated) {
                $q->where('periode_pendaftaran_id', $validated['periode_id']);
            });
        }

        $siswa = $query->orderBy('nama_lengkap')
            ->paginate((int) $request->input('per_page', 10))
            ->withQueryString();

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'data' => $siswa,
            ]);
        }

        $kelasAsal = KelasAsal::orderBy('nama_kelas')->get();
        $tahunAjaranList = PeriodePendaftaran::whereNotNull('tahun_ajaran')
            ->distinct()
            ->orderBy('tahun_ajaran', 'desc')
            ->pluck('tahun_ajaran');

        return view('auth.siswa.index', compact('siswa', 'kelasAsal', 'tahunAjaranList'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'nisn' => 'required|string|size:10|unique:siswa,nisn',
            'nis' => 'required|string|max:10|unique:siswa,nis',
            'nama_lengkap' => 'required|string|max:150',
            'kelas_asal_id' => 'nullable|uuid|exists:kelas_asal,id',
            'jenis_kelamin' => 'nullable|in:L,P',
            'tanggal_lahir' => 'nullable|date',
            'angkatan' => 'nullable|string|max:9',
        ], [
            'nisn.required' => 'NISN wajib diisi.',
            'nisn.size' => 'NISN harus berjumlah 10 karakter.',
            'nisn.unique' => 'Data siswa dengan NISN ini sudah pernah didaftarkan.',
            'nis.required' => 'NIS wajib diisi.',
            'nis.max' => 'NIS maksimal 10 karakter.',
            'nis.unique' => 'Data siswa dengan NIS ini sudah pernah didaftarkan.',
            'nama_lengkap.required' => 'Nama lengkap wajib diisi.',
            'nama_lengkap.max' => 'Nama lengkap maksimal 150 karakter.',
            'kelas_asal_id.exists' => 'Kelas asal yang dipilih tidak valid.',
            'jenis_kelamin.in' => 'Jenis kelamin harus L atau P.',
            'tanggal_lahir.date' => 'Format tanggal lahir tidak valid.',
        ]);

        // is_active selalu false saat pembuatan (default)
        $validated['is_active'] = false;

        $siswa = Siswa::create($validated);

        return $this->handleWriteResponse($request, [
            'success' => true,
            'message' => 'Berhasil menambahkan data siswa',
            'data' => $siswa,
        ], 201);
    }

    public function show(Request $request, string $id)
    {
        $siswa = Siswa::with('kelasAsalRelation')->findOrFail($id);

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'message' => 'Berhasil mengambil detail siswa',
                'data' => $siswa,
            ]);
        }

        $kelasAsal = KelasAsal::orderBy('nama_kelas')->get();

        return view('auth.siswa.detail', compact('siswa', 'kelasAsal'));
    }

    public function update(Request $request, string $id)
    {
        $siswa = Siswa::findOrFail($id);

        $validated = $request->validate([
            'nisn' => 'sometimes|string|size:10|unique:siswa,nisn,'.$id,
            'nis' => 'sometimes|string|max:10|unique:siswa,nis,'.$id,
            'nama_lengkap' => 'sometimes|string|max:150',
            'kelas_asal_id' => 'nullable|uuid|exists:kelas_asal,id',
            'jenis_kelamin' => 'nullable|in:L,P',
            'tanggal_lahir' => 'nullable|date',
            'angkatan' => 'nullable|string|max:9',
            'is_active' => 'boolean',
        ], [
            'nisn.size' => 'NISN harus berjumlah 10 karakter.',
            'nisn.unique' => 'Data siswa dengan NISN ini sudah pernah didaftarkan.',
            'nis.max' => 'NIS maksimal 10 karakter.',
            'nis.unique' => 'Data siswa dengan NIS ini sudah pernah didaftarkan.',
            'nama_lengkap.max' => 'Nama lengkap maksimal 150 karakter.',
            'kelas_asal_id.exists' => 'Kelas asal yang dipilih tidak valid.',
            'jenis_kelamin.in' => 'Jenis kelamin harus L atau P.',
            'tanggal_lahir.date' => 'Format tanggal lahir tidak valid.',
        ]);

        $siswa->update($validated);

        return $this->handleWriteResponse($request, [
            'success' => true,
            'message' => 'Berhasil mengubah data siswa',
            'data' => $siswa,
        ]);
    }

    public function destroy(Request $request, string $id)
    {

        $validated = $request->validate(
            [
                'isProfile' => 'nullable|boolean',
            ]
        );

        $siswa = Siswa::findOrFail($id);
        $siswa->delete();

        if ($request->boolean('isProfile')) {
            return redirect()
                ->route('admin-siswa.index')
                ->with('success', 'berhasil menghapus data siswa');

        }

        return $this->handleWriteResponse($request, [
            'success' => true,
            'message' => 'Berhasil menghapus data siswa',
        ]);

    }
}
