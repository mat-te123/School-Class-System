<x-app-layout title="Hasil Seleksi">
    <div x-data="{
        showConfirmModal: false,
        showDownloadModal: false,
        showPublishModal: @js($errors->has('tanggal_pengumuman')),
        publishMode: @js($errors->has('tanggal_pengumuman') ? 'automatic' : 'manual'),
        downloadFormat: 'pdf',
        ModalUrl: '',
        mainTitle: '',
        subTitle: '',
    }" @keydown.escape.window="showDownloadModal = false; showPublishModal = false" class="flex flex-1 flex-col">

        <div class="flex flex-row justify-between items-end py-6 px-8 border border-b-black">
            <div class="flex flex-col">
                <div class="flex flex-row items-center gap-2">
                    <h1 class="mainTitle">
                        Hasil Seleksi
                    </h1>
                    @if (!$isFinal)
                        <span class="text-sm leading-5 font-medium bg-amber-50 text-amber-600 px-2 py-1 rounded-lg">
                            draft / semetara
                        </span>
                    @else
                        <span class="text-sm leading-5 font-medium bg-purple-50 text-purple-600 px-4 py-1 rounded-lg ">
                            final
                        </span>
                    @endif
                    @if ($isFinal)
                        @if (!$isPublished)
                            <span class="text-sm leading-5 font-medium bg-blue-50 text-blue-600 px-2 py-1 rounded-lg ">
                                belum dipublish
                            </span>
                        @else
                            <span class="text-sm leading-5 font-medium bg-green-50 text-green-600 px-2 py-1 rounded-lg">
                                sudah dipublish
                            </span>
                        @endif

                    @endif


                </div>

                <span class="subTitle">
                    Kelola dan tinjau hasil seleksi siswa sebelum difinalisasi
                </span>
            </div>
            @if ($isFinal && $isPublished)
                <button class="negative-primary-button w-fit whitespace-nowrap h-fit"
                    @click="showDownloadModal = true;">
                    Download data hasil
                </button>
            @endif
            <div x-show="showDownloadModal" x-cloak x-transition.opacity
                class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 px-4"
                @click.self="showDownloadModal = false">
                <div class="w-full max-w-md rounded-lg bg-white p-6 shadow-xl" @click.stop>
                    <div class="flex items-start justify-between gap-4">
                        <div>
                            <h2 class="text-lg font-semibold">Download data hasil</h2>
                            <p class="mt-1 text-sm text-gray-600">Pilih format file yang ingin diunduh.</p>
                        </div>
                        <button type="button" class="text-2xl leading-none text-gray-500" aria-label="Tutup modal"
                            @click="showDownloadModal = false">&times;</button>
                    </div>

                    <label for="download-format" class="mt-5 block text-sm font-medium text-gray-700">Format</label>
                    <select id="download-format" x-model="downloadFormat" class="select-primary mt-2 w-full text-sm">
                        <option value="pdf">PDF</option>
                        <option value="csv">CSV</option>
                    </select>

                    <div class="mt-6 flex justify-end gap-2">
                        <button type="button"
                            class="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-700 hover:bg-gray-50"
                            @click="showDownloadModal = false">Batal</button>
                        <a x-show="downloadFormat === 'pdf'"
                            href="{{ route('admin.laporan.export.hasil-penjurusan', ['periode_id' => request('periode_id'), 'format' => 'pdf']) }}"
                            class="primary-button" @click="showDownloadModal = false">Download</a>
                        <a x-show="downloadFormat === 'csv'"
                            href="{{ route('admin.laporan.export.hasil-penjurusan', ['periode_id' => request('periode_id'), 'format' => 'csv']) }}"
                            class="primary-button" @click="showDownloadModal = false">Download</a>
                    </div>
                </div>
            </div>
        </div>

        <div class="flex min-h-0 flex-1 flex-col gap-4 px-8 py-6">
            <a href="{{ route('periode-penjurusan.show', ['id' => request('periode_id')]) }}" class="back-button">
                Kembali
            </a>
            @if ($summary['detail_kelas']->isEmpty())
                <h2 class="text-base font-semibold leading-6">
                    Ringkasan Data Umum
                </h2>
                <div
                    class="bg-gray-50 flex flex-col p-4 border border-gray-300 rounded-lg gap-2 w-fit shadow-lg shadow-black/5">
                    <div class="flex flex-col border-l border-red-600 px-4">
                        <span class="text-lg font-semibold">Data tidak ditemukan</span>
                        <span class="text-base font-normal">Tidak ada siswa yang ditempatkan pada kelas ini
                        </span>
                    </div>
                </div>
            @else
                <h2 class="text-base font-semibold leading-6">
                    Ringkasan Data Umum
                </h2>
                <div class="flex flex-row w-full justify-start gap-8">
                    @php
                        $items = [
                            'Siswa' => [
                                'title' => 'Total Siswa',
                                'count' => $summary['total_siswa'],
                            ],
                            'Total kelas' => [
                                'title' => 'Total Kelas',
                                'count' => $summary['total_kelas'],
                            ],
                        ];
                    @endphp
                    @if ($items['Total kelas']['count'] < 2)
                        <div
                            class="bg-gray-50 flex flex-col p-4 border border-gray-300 rounded-lg gap-2 w-fit shadow-lg shadow-black/5">
                            <div class="flex flex-col border-l border-green-600 px-4">
                                <span class="text-lg font-semibold">{{ $items['Siswa']['title'] }}</span>
                                <span class="text-base font-normal">{{ $items['Siswa']['count'] }} siswa</span>
                            </div>
                        </div>
                    @else
                        @foreach ($items as $key => $value)
                            <div
                                class="bg-gray-50 flex flex-col p-4 border border-gray-300 rounded-lg gap-2 w-fit shadow-lg shadow-black/5">
                                <div class="flex flex-col border-l border-green-600 px-4">
                                    <span class="text-lg font-semibold">{{ $value['title'] }}</span>
                                    <span class="text-base font-normal">{{ $value['count'] }} @if ($value['title'] === 'Total Siswa')
                                            siswa
                                        @else
                                            kelas
                                        @endif
                                    </span>
                                </div>
                            </div>
                        @endforeach
                    @endif

                </div>

                <h2 class="text-base font-semibold leading-6">
                    Ringkasan Data Perkelas
                </h2>
                <div class="flex flex-row w-full justify-start gap-8">
                    @foreach ($summary['detail_kelas'] as $key => $value)
                        <div
                            class="flex flex-col p-4 border {{ $value['total'] > 32 ? 'bg-red-100' : 'bg-white' }} border-gray-300 rounded-lg gap-2 w-fit shadow-lg shadow-black/5">
                            <div
                                class="flex flex-col border-l {{ $value['total'] > 32 ? 'border-red-600' : 'border-green-600' }} px-4">
                                <span class="text-lg font-semibold">{{ $value['nama_menu'] }}</span>
                                <span class="text-base font-normal">{{ $value['total'] }} siswa</span>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif

            <div class="flex flex-row w-full justify-between items-end">
                <div class="flex flex-col w-full ">
                    <h2 class="mainTitle text-xl">
                        Daftar Hasil Seleksi Siswa
                    </h2>
                    <span class="subTitle">
                        Hasil seleksi siswa
                    </span>

                </div>
                <div class="flex flex-row items-center gap-2">
                    @if ($periode)
                        <a href="{{ route('admin.hasil-penjurusan.tiebreaker', ['periode_id' => $periode->id]) }}"
                            class="negative-primary-button w-fit whitespace-nowrap">
                            Atur &amp; Cek Tiebreaker
                            @if (!empty($tieCasesCount) && $tieCasesCount > 0)
                                <span class="ml-1 rounded-full bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-800">
                                    {{ $tieCasesCount }}
                                </span>
                            @endif
                        </a>
                    @endif
                @if (!$isFinal)
                    @if (!$results->isEmpty())
                        <button type="button"
                            @click="
                        showConfirmModal = true;
                        ModalUrl='{{ route('admin.hasil-penjurusan.lock') }}';
                        mainTitle='Finalisasi Hasil Seleksi Siswa' ;
                        subTitle='Apakah anda yakin ingin memfinalisasi hasil seleksi siswa untuk periode ini? Setelah difinalisasi, data tidak dapat diubah lagi.' "
                            class="primary-button w-fit whitespace-nowrap">
                            Finalisasi Hasil Seleksi
                        </button>
                    @else
                        <button type="button" disabled
                            class="primary-button w-fit whitespace-nowrap opacity-50 cursor-not-allowed">
                            Finalisasi Hasil Seleksi
                        </button>
                    @endif
                @else
                    <div class="flex flex-row gap-2">
                        @if (!$isPublished)
                            <button type="button"
                                @click="
                            showConfirmModal = true; 
                            ModalUrl='{{ route('admin.hasil-penjurusan.unlock') }}'
                        ; mainTitle='Buka Finalisasi Hasil Seleksi Siswa';
                        subTitle='Apakah anda yakin ingin membuka finalisasi hasil seleksi siswa untuk periode ini? Setelah dibuka, data dapat diubah kembali.'"
                                class="negative-primary-button whitespace-nowrap w-fit">
                                Buka Finalisasi
                            </button>
                        @endif
                        @if ($isPublished)
                            <button type="button"
                                @click="showConfirmModal = true; ModalUrl='{{ route('admin.hasil-penjurusan.unpublish') }}';
                        mainTitle='Batalkan Publikasi Hasil Seleksi';
                        subTitle='Apakah anda yakin ingin membatalkan publikasi hasil seleksi siswa untuk periode ini? Setelah dibatalkan, data tidak dapat diakses oleh siswa.'"
                                class="primary-button whitespace-nowrap w-fit">
                                Batalkan Publikasi Hasil Seleksi
                            </button>
                        @else
                            <button type="button"
                                @click="showPublishModal = true"
                                class="primary-button whitespace-nowrap w-fit">
                                Publikasikan Hasil Seleksi
                            </button>
                        @endif

                    </div>
                @endif
                </div>
            </div>

            <form method="GET" action="{{ route('admin.hasil-penjurusan.index') }}"
                class="flex flex-row  p-3 justify-between bg-gray-200 border border-gray-300 rounded-lg w-full gap-2">
                <input type="hidden" name="periode_id" value="{{ request()->input('periode_id') }}">
                <input type="text" placeholder="Cari nama, NISN, atau NIS..." name="search"
                    value="{{ request()->input('search') }}" oninput="this.value = this.value.toLowerCase()"
                    class="text-sm px-4 py-2 rounded-lg border border-gray-400 w-full">

                <select name="paket_menu_pilihan_id" onchange="this.form.submit()" class="select-primary text-sm">
                    <option value="">Pilihan Kelas : semua</option>
                    @foreach ($AllKelas as $value)
                        <option value="{{ $value->id }}"
                            {{ request()->input('paket_menu_pilihan_id') === $value->id ? 'selected' : '' }}>
                            Pilihan
                            Kelas :
                            {{ $value->nama_menu }}</option>
                    @endforeach
                </select>
            </form>
            <div class="table-container">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Nama Siswa</th>
                            <th>NISN</th>
                            <th>NIS</th>
                            <th>Kelas Pilihan</th>
                            <th>Skor</th>
                            @if (!$isFinal)
                                <th>Aksi</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @if ($results->isEmpty())
                            <tr class="h-full">
                                <td colspan="7" class="text-center py-6">
                                    <div class="flex flex-col items-center justify-center py-12 px-2  ">
                                        <h3 class="mainTitle text-lg">
                                            Data tidak ditemukan

                                        </h3>

                                        <p class="subTitle text-sm">
                                            Belum ada siswa yang memilih kelas
                                        </p>

                                    </div>
                                </td>
                            </tr>
                        @else
                            @foreach ($results as $index => $item)
                                <tr class="group ">
                                    <th>
                                        {{ $index + 1 }}
                                    </th>
                                    <td>
                                        <div
                                            class="flex flex-row items-center gap-2 lowercase justify-between text-md">

                                            {{ $item->siswa->nama_lengkap }}
                                            <a href="{{ route('siswa.show', $item->siswa->id) }}"
                                                class="opacity-0 group-hover:opacity-100 bg-white hover:bg-gray-300 rounded-lg p-1 transition-all duration-100 ease-in-out active:scale-110 active:shadow-lg">
                                                <img src="{{ asset('Icon/Arrow_down.svg') }}" alt="Arrow icon"
                                                    class="w-4 h-4">
                                            </a>
                                        </div>
                                    </td>
                                    <td>
                                        {{ $item->siswa->nisn }}
                                    </td>
                                    <td>
                                        {{ $item->siswa->nis }}
                                    </td>
                                    <td>
                                        {{ $item->paketMenuPilihan->nama_menu }}
                                    </td>
                                    <td>
                                        {{ $item->skor_penempatan }}
                                    </td>
                                    @if (!$isFinal)
                                        <td>
                                            <button type="button"
                                                @click="window.location.href='{{ route('admin.hasil-penjurusan.show-siswa', ['siswaId' => $item->siswa_id, 'periode_id' => $item->periode_pendaftaran_id]) }}'"
                                                class="p-1 bg-blue-50 hover:bg-blue-300 rounded-lg transition-all duration-100 ease-in-out active:scale-110 active:shadow-lg">
                                                <img src="{{ asset('Icon/Edit.svg') }}" alt="edit icon">
                                            </button>
                                        </td>
                                    @endif

                                </tr>
                            @endforeach


                        @endif
                    </tbody>
                </table>
                @if ($results->hasPages())
                    <div class="flex flex-row py-3 px-4 bg-[#f3f4f6] w-full justify-between items-center text-sm">
                        <p class="text-gray-500 text-sm leading-5">
                            {{ $results->firstItem() ?? 0 }} sampai {{ $results->lastItem() ?? 0 }} dari
                            {{ $results->total() }} hasil
                        </p>
                        <div class="flex flex-row w-fit gap-3 items-center">
                            @if ($results->onFirstPage())
                                <span class="text-gray-400 cursor-not-allowed">&lt; sebelum</span>
                            @else
                                <a href="{{ $results->previousPageUrl() }}"
                                    class="text-gray-800  hover:underline">&lt;
                                    sebelum</a>
                            @endif
                            <div class="flex flex-row gap-2 ">
                                @for ($halaman = 1; $halaman <= $results->lastPage(); $halaman++)
                                    <a href="{{ $results->url($halaman) }}"
                                        class="rounded {{ $halaman == $results->currentPage() ? ' text-gray-800 font-bold' : 'text-gray-500 hover:text-gray-800 font-bold' }}">
                                        {{ $halaman }}
                                    </a>
                                @endfor
                            </div>
                            @if ($results->hasMorePages())
                                <a href="{{ $results->nextPageUrl() }}"
                                    class="text-gray-800 hover:underline">selanjutnya
                                    &gt;</a>
                            @else
                                <span class="text-gray-500 cursor-not-allowed">selanjutnya &gt;</span>
                            @endif
                        </div>
                    </div>
                @endif

            </div>

        </div>
        @if ($periode)
            <div x-show="showPublishModal" x-cloak x-transition.opacity
                class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 px-4"
                @click.self="showPublishModal = false">
                <section role="dialog" aria-modal="true" aria-labelledby="publish-title"
                    class="w-full max-w-lg rounded-lg bg-white p-6 shadow-xl" @click.stop>
                    <div class="flex items-start justify-between gap-4">
                        <div>
                            <h2 id="publish-title" class="text-lg font-semibold">Publikasikan hasil seleksi</h2>
                            <p class="mt-1 text-sm text-gray-600">Pilih kapan hasil dapat diakses oleh siswa.</p>
                        </div>
                        <button type="button" class="text-2xl leading-none text-gray-500" aria-label="Tutup modal"
                            @click="showPublishModal = false">&times;</button>
                    </div>

                    <fieldset class="mt-5 grid gap-3">
                        <legend class="mb-2 text-sm font-medium text-gray-700">Waktu publikasi</legend>
                        <label class="flex cursor-pointer gap-3 rounded-lg border p-3"
                            :class="publishMode === 'manual' ? 'border-blue-600 bg-blue-50' : 'border-gray-300'">
                            <input type="radio" name="publish-mode" value="manual" x-model="publishMode"
                                class="mt-1 accent-blue-700">
                            <span>
                                <span class="block text-sm font-semibold">Manual — publikasikan sekarang</span>
                                <span class="mt-1 block text-sm text-gray-600">Hasil langsung dapat diakses siswa.</span>
                            </span>
                        </label>
                        <label class="flex cursor-pointer gap-3 rounded-lg border p-3"
                            :class="publishMode === 'automatic' ? 'border-blue-600 bg-blue-50' : 'border-gray-300'">
                            <input type="radio" name="publish-mode" value="automatic" x-model="publishMode"
                                class="mt-1 accent-blue-700">
                            <span>
                                <span class="block text-sm font-semibold">Otomatis — jadwalkan publikasi</span>
                                <span class="mt-1 block text-sm text-gray-600">Pilih tanggal dan waktu publikasi.</span>
                            </span>
                        </label>
                    </fieldset>

                    <div x-show="publishMode === 'automatic'" x-cloak class="mt-4">
                        <form method="POST" action="{{ route('periode-penjurusan.update', ['id' => $periode->id]) }}"
                            class="grid gap-2">
                            @csrf
                            @method('PUT')
                            <label for="tanggal_pengumuman" class="text-sm font-medium text-gray-700">
                                Tanggal dan waktu
                            </label>
                            <input id="tanggal_pengumuman" name="tanggal_pengumuman" type="datetime-local" required
                                min="{{ $periode->tanggal_buka?->format('Y-m-d\TH:i') }}"
                                max="{{ $periode->tanggal_tutup?->format('Y-m-d\TH:i') }}"
                                value="{{ old('tanggal_pengumuman', $periode->tanggal_pengumuman?->format('Y-m-d\TH:i')) }}"
                                aria-describedby="publish-schedule-help"
                                @error('tanggal_pengumuman') aria-invalid="true" @enderror
                                class="rounded-lg border border-gray-300 px-3 py-2">
                            <p id="publish-schedule-help" class="text-sm text-gray-600">
                                Publikasi akan aktif otomatis pada waktu yang dipilih.
                            </p>
                            @error('tanggal_pengumuman')
                                <p role="alert" class="text-sm text-red-700">{{ $message }}</p>
                            @enderror
                            <div class="mt-4 flex justify-end gap-2">
                                <button type="button"
                                    class="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-700 hover:bg-gray-50"
                                    @click="showPublishModal = false">Batal</button>
                                <button type="submit" class="primary-button w-fit">Simpan jadwal</button>
                            </div>
                        </form>
                    </div>

                    <div x-show="publishMode === 'manual'" x-cloak class="mt-4">
                        <p class="text-sm text-gray-600">
                            Publikasi otomatis yang tersimpan sebelumnya akan dihapus.
                        </p>
                        <div class="mt-6 flex justify-end gap-2">
                            <button type="button"
                                class="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-700 hover:bg-gray-50"
                                @click="showPublishModal = false">Batal</button>
                            <form method="POST" action="{{ route('admin.hasil-penjurusan.publish') }}">
                                @csrf
                                <input type="hidden" name="periode_id" value="{{ $periode->id }}">
                                <button type="submit" class="primary-button w-fit">Publikasikan sekarang</button>
                            </form>
                        </div>
                    </div>
                </section>
            </div>
        @endif
        <x-hasil-seleksi-confirm-modal />

    </div>


</x-app-layout>
