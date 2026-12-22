<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessLegerImportJob;
use App\Models\KelasAsal;
use App\Models\RiwayatUploadLeger;
use App\Services\LegerImportService;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class LegerImportController extends Controller
{
    protected LegerImportService $importService;

    public function __construct(LegerImportService $importService)
    {
        $this->importService = $importService;
    }

    /**
     * Mengimpor file XLSX Leger secara Asynchronous (Background Queue Job) atau Synchronous.
     *
     * @return JsonResponse
     */
    public function store(Request $request)
    {
        // Hanya admin yang boleh upload file Leger Excel
        $user = Auth::guard('web')->user();
        if (! $user || $user->role !== 'admin') {
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Akses ditolak. Hanya admin yang dapat mengunggah file Leger Excel.',
                ], 403);
            }

            return redirect()->back()->with('error', 'Akses ditolak. Hanya admin yang dapat mengunggah file Leger Excel.');
        }

        if ($request->hasFile('excel_file_ganjil') || $request->hasFile('excel_file_genap')) {
            return $this->handleDualSemesterImport($request);
        }

        // 1. Deteksi file yang diunggah
        $uploadedFile = $request->file('file')
            ?? $request->file('excel')
            ?? $request->file('leger')
            ?? collect($request->allFiles())->first();

        // 2. Jika tidak ada file
        if (! $uploadedFile) {
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validasi file gagal.',
                    'errors' => [
                        'file' => ['File XLSX Leger wajib diunggah pada field "file".'],
                    ],
                ], 422);
            }

            return redirect()->back()->with('error', 'File XLSX Leger wajib diunggah.');
        }

        // 3. Validasi ekstensi
        $extension = strtolower($uploadedFile->getClientOriginalExtension());
        if (! in_array($extension, ['xlsx', 'xls'])) {
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validasi file gagal.',
                    'errors' => [
                        'file' => ['Format file harus berupa .xlsx atau .xls'],
                    ],
                ], 422);
            }

            return redirect()->back()->with('error', 'Format file harus berupa .xlsx atau .xls.');
        }

        // 3b. Validasi ukuran file maksimal 5 MB
        $maxSizeBytes = 5 * 1024 * 1024; // 5 MB
        if ($uploadedFile->getSize() > $maxSizeBytes) {
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validasi file gagal.',
                    'errors' => [
                        'file' => ['Ukuran file maksimal 5 MB.'],
                    ],
                ], 422);
            }

            return redirect()->back()->with('error', 'Ukuran file maksimal 5 MB.');
        }

        // 4. Validasi kelas_asal_id dan angkatan wajib diisi dari form data
        $kelasAsalId = $request->input('kelas_asal_id') ?? $request->input('kelas_id');
        $angkatanInput = $request->input('angkatan');

        $validationErrors = [];

        if (empty($kelasAsalId)) {
            $validationErrors['kelas_asal_id'] = ['Field kelas_asal_id wajib diisi.'];
        } else {
            $kelasModel = KelasAsal::where('id', $kelasAsalId)
                ->orWhere('nama_kelas', $kelasAsalId)
                ->first();
            if (! $kelasModel) {
                $validationErrors['kelas_asal_id'] = ['Kelas asal dengan ID atau nama tersebut tidak ditemukan.'];
            }
        }

        if (empty($angkatanInput)) {
            $validationErrors['angkatan'] = ['Field angkatan wajib diisi. Contoh: 2024 atau 2024/2025'];
        }

        if (! empty($validationErrors)) {
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validasi gagal.',
                    'errors' => $validationErrors,
                ], 422);
            }

            return redirect()->back()->with('error', reset($validationErrors)[0]);
        }

        // Ambil tahun pertama (4 digit) untuk angkatan (contoh: "2024/2025" -> "2024")
        $angkatan = $this->extractTahunAngkatan($angkatanInput);

        // Ambil nama kelas dari model yang sudah ditemukan
        $kelasNama = $kelasModel->nama_kelas;

        // 5. Cek duplikat: kelas_asal_id + angkatan sudah ada di riwayat_upload_leger
        $appendNewSubjects = $request->boolean('append_new_subjects', false);

        $duplicate = RiwayatUploadLeger::where('kelas_asal_id', $kelasModel->id)
            ->where('angkatan', $angkatan)
            ->where('status', 'completed')
            ->first();

        if ($duplicate && ! $appendNewSubjects) {
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => "File Leger untuk Kelas '{$kelasNama}' Angkatan '{$angkatan}' sudah pernah diunggah ({$duplicate->file_name}). Satu kelas dan angkatan hanya diizinkan 1 file Excel.",
                ], 409);
            }

            return redirect()->back()->with('error', "File Leger untuk Kelas '{$kelasNama}' Angkatan '{$angkatan}' sudah pernah diunggah. Satu kelas dan angkatan hanya diizinkan 1 file Excel.");
        }

        try {
            // 6. Simpan file sementara di storage
            $fileName = 'leger_'.Str::uuid().'.'.$extension;
            $savedPath = $uploadedFile->storeAs('leger_imports', $fileName);
            $fullPath = storage_path('app/'.$savedPath);

            // Jika file tersimpan di storage/app/private
            if (! file_exists($fullPath) && file_exists(storage_path('app/private/'.$savedPath))) {
                $fullPath = storage_path('app/private/'.$savedPath);
            }

            $userId = Auth::id() ?? $request->user()?->id;

            // 7. Opsi: Jika meminta respon langsung / sync
            if ($request->boolean('sync', false)) {
                $result = $this->importService->importFromXlsx($fullPath, $userId, $kelasAsalId, $angkatan, $appendNewSubjects);

                $syncMessage = ($result['mode'] ?? 'full') === 'append_new_subjects'
                    ? 'Mata pelajaran baru dari file XLSX Leger berhasil ditambahkan tanpa menimpa nilai lama.'
                    : 'File XLSX Leger berhasil diimpor ke database secara langsung (sync).';

                return $this->handleWriteResponse($request, [
                    'success' => true,
                    'message' => $syncMessage,
                    'file_url' => url('/leger/download/'.$fileName),
                    'summary' => $result,
                ]);
            }

            // 8. Asynchronous Mode (Background Queue Job) - Respon Instan (< 50ms)
            ProcessLegerImportJob::dispatch($fullPath, $userId, $kelasAsalId, $angkatan, $appendNewSubjects);

            return $this->handleWriteResponse($request, [
                'success' => true,
                'message' => 'File XLSX Leger berhasil diterima dan sedang diproses di background queue (Asynchronous).',
                'status' => 'queued',
                'file_name' => $fileName,
                'file_url' => url('/leger/download/'.$fileName),
                'kelas' => $kelasNama,
                'angkatan' => $angkatan,
            ], 202);
        } catch (Exception $e) {
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Gagal mengunggah file XLSX: '.$e->getMessage(),
                ], 500);
            }
            report($e);

            return redirect()->back()->with('error', 'Gagal mengunggah file XLSX. Periksa file dan data yang dikirim, lalu coba lagi.');
        }
    }

    /**
     * Mengunduh file XLSX Leger berdasarkan nama file.
     *
     * @return BinaryFileResponse|JsonResponse
     */
    public function download(string $filename)
    {
        $filename = basename($filename);

        $possiblePaths = [
            storage_path('app/public/leger_imports/'.$filename),
            storage_path('app/private/leger_imports/'.$filename),
            storage_path('app/leger_imports/'.$filename),
            storage_path('app/'.$filename),
        ];

        foreach ($possiblePaths as $path) {
            if (file_exists($path)) {
                return response()->download($path, $filename, [
                    'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                ]);
            }
        }

        return response()->json([
            'success' => false,
            'message' => 'File XLSX Leger tidak ditemukan pada server.',
        ], 404);
    }

    /**
     * Mengambil riwayat dan tracking unggah file Leger Excel berdasarkan kelas dan angkatan.
     *
     * @return JsonResponse|View
     */
    public function index(Request $request)
    {
        $user = Auth::guard('web')->user() ?? Auth::user();

        if (! $user || $user->role !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Akses ditolak. Hanya admin yang dapat melihat riwayat Leger.',
            ], 403);
        }

        $validated = $request->validate([
            'nama_kelas' => 'nullable|string|max:50',
            'angkatan' => 'nullable|string|max:10',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $query = RiwayatUploadLeger::with(['kelasAsal', 'uploader']);

        if (! empty($validated['nama_kelas'])) {
            $query->where('nama_kelas', $validated['nama_kelas']);
        }

        if (! empty($validated['angkatan'])) {
            $query->where('angkatan', $validated['angkatan']);
        }

        $history = $query->orderBy('created_at', 'desc')->paginate((int) $request->input('per_page', 10));

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => 'Berhasil mengambil riwayat unggah file Leger Excel.',
                'data' => $history,
            ]);
        }

        return view('auth.leger-page.index', compact('history'));
    }

    /**
     * Menangani unggah 2 file Excel Leger sekaligus (Semester Ganjil & Semester Genap).
     */
    private function handleDualSemesterImport(Request $request)
    {
        $fileGanjil = $request->file('excel_file_ganjil');
        $fileGenap = $request->file('excel_file_genap');

        $errors = [];
        if (! $fileGanjil) {
            $errors['excel_file_ganjil'] = ['File Excel Semester Ganjil wajib diunggah.'];
        } elseif ($err = $this->validateExcelFile($fileGanjil)) {
            $errors['excel_file_ganjil'] = [$err];
        }

        if (! $fileGenap) {
            $errors['excel_file_genap'] = ['File Excel Semester Genap wajib diunggah.'];
        } elseif ($err = $this->validateExcelFile($fileGenap)) {
            $errors['excel_file_genap'] = [$err];
        }

        $kelasAsalId = $request->input('kelas_asal_id') ?? $request->input('kelas_id');
        $angkatanInput = $request->input('angkatan');
        $kelasModel = null;

        if (empty($kelasAsalId)) {
            $errors['kelas_asal_id'] = ['Field kelas_asal_id wajib diisi.'];
        } else {
            $kelasModel = KelasAsal::where('id', $kelasAsalId)
                ->orWhere('nama_kelas', $kelasAsalId)
                ->first();
            if (! $kelasModel) {
                $errors['kelas_asal_id'] = ['Kelas asal dengan ID atau nama tersebut tidak ditemukan.'];
            }
        }

        if (empty($angkatanInput)) {
            $errors['angkatan'] = ['Field angkatan wajib diisi. Contoh: 2024 atau 2024/2025'];
        }

        if (! empty($errors)) {
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validasi gagal.',
                    'errors' => $errors,
                ], 422);
            }

            return redirect()->back()->with('error', reset($errors)[0]);
        }

        $angkatan = $this->extractTahunAngkatan($angkatanInput);
        $kelasNama = $kelasModel->nama_kelas;
        $appendNewSubjects = $request->boolean('append_new_subjects', false);

        foreach (['Ganjil', 'Genap'] as $semester) {
            $duplicate = RiwayatUploadLeger::where('kelas_asal_id', $kelasModel->id)
                ->where('angkatan', $angkatan)
                ->where('semester', $semester)
                ->where('status', 'completed')
                ->first();

            if ($duplicate && ! $appendNewSubjects) {
                $msg = "File Leger untuk Kelas '{$kelasNama}' Angkatan '{$angkatan}' Semester '{$semester}' sudah pernah diunggah ({$duplicate->file_name}).";
                if ($request->wantsJson() || $request->ajax()) {
                    return response()->json(['success' => false, 'message' => $msg], 409);
                }

                return redirect()->back()->with('error', $msg);
            }
        }

        try {
            $storedGanjil = $this->storeUploadedLegerFile($fileGanjil, 'ganjil');
            $storedGenap = $this->storeUploadedLegerFile($fileGenap, 'genap');
            $userId = Auth::id() ?? $request->user()?->id;

            if ($request->boolean('sync', false)) {
                $resultGanjil = $this->importService->importFromXlsx(
                    $storedGanjil['fullPath'],
                    $userId,
                    $kelasAsalId,
                    $angkatan,
                    $appendNewSubjects,
                    'Ganjil'
                );
                $resultGenap = $this->importService->importFromXlsx(
                    $storedGenap['fullPath'],
                    $userId,
                    $kelasAsalId,
                    $angkatan,
                    $appendNewSubjects,
                    'Genap'
                );

                return $this->handleWriteResponse($request, [
                    'success' => true,
                    'message' => 'File XLSX Leger Semester Ganjil dan Semester Genap berhasil diimpor.',
                    'summary' => [
                        'ganjil' => $resultGanjil,
                        'genap' => $resultGenap,
                    ],
                ]);
            }

            ProcessLegerImportJob::dispatch($storedGanjil['fullPath'], $userId, $kelasAsalId, $angkatan, $appendNewSubjects, 'Ganjil');
            ProcessLegerImportJob::dispatch($storedGenap['fullPath'], $userId, $kelasAsalId, $angkatan, $appendNewSubjects, 'Genap');

            return $this->handleWriteResponse($request, [
                'success' => true,
                'message' => 'File XLSX Leger Semester Ganjil dan Semester Genap berhasil diterima dan sedang diproses.',
                'status' => 'queued',
                'kelas' => $kelasNama,
                'angkatan' => $angkatan,
            ], 202);
        } catch (Exception $e) {
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Gagal mengunggah file XLSX: '.$e->getMessage(),
                ], 500);
            }
            report($e);

            return redirect()->back()->with('error', 'Gagal mengunggah file XLSX. Periksa file dan data yang dikirim, lalu coba lagi.');
        }
    }

    /**
     * Memvalidasi ekstensi dan ukuran file Excel yang diunggah.
     */
    private function validateExcelFile($uploadedFile): ?string
    {
        $extension = strtolower($uploadedFile->getClientOriginalExtension());
        if (! in_array($extension, ['xlsx', 'xls'])) {
            return 'Format file harus berupa .xlsx atau .xls';
        }

        if ($uploadedFile->getSize() > 5 * 1024 * 1024) {
            return 'Ukuran file maksimal 5 MB.';
        }

        return null;
    }

    /**
     * Menyimpan file Excel leger yang diunggah ke storage dan mengembalikan path lengkapnya.
     */
    private function storeUploadedLegerFile($uploadedFile, string $prefix): array
    {
        $extension = strtolower($uploadedFile->getClientOriginalExtension());
        $fileName = "leger_{$prefix}_".Str::uuid().'.'.$extension;
        $savedPath = $uploadedFile->storeAs('leger_imports', $fileName);
        $fullPath = storage_path('app/'.$savedPath);

        if (! file_exists($fullPath) && file_exists(storage_path('app/private/'.$savedPath))) {
            $fullPath = storage_path('app/private/'.$savedPath);
        }

        return [
            'fileName' => $fileName,
            'fullPath' => $fullPath,
        ];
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
