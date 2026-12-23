@props(['isSiswaLoggedIn' => false])

<div {{ $attributes->merge([
    'class' => 'flex flex-col bg-white p-6 border-t border-slate-200 gap-6 h-full',
]) }}
    x-data="{ semesterGanjil: true }">

    @if ($nilaiData_ganjil->isEmpty() && $nilaiData_genap->isEmpty())
        <div class="bg-gray-50 border border-gray-300 rounded-lg flex flex-col items-center justify-center py-12 px-2">
            <h3 class="mainTitle text-lg">Data tidak tersedia</h3>
            <p class="subTitle text-sm">Nilai siswa belum terinput pada sistem</p>
        </div>
    @else
        {{-- Kartu Rata-Rata Nilai --}}
        <div class="flex flex-col p-4 bg-white border border-slate-200 rounded-lg gap-4 w-fit">
            <div class="flex flex-col border-l-2 border-blue-500 pl-4 gap-1">
                <span class="text-sm text-gray-600">
                    Rata Rata Nilai Siswa (<span x-text="semesterGanjil ? 'Ganjil' : 'Genap'"></span>)
                </span>
                <span class="text-md leading-5 font-medium text-slate-800">
                    <span x-show="semesterGanjil">{{ $rata_rata_ganjil ?? '-' }}</span>
                    <span x-show="!semesterGanjil" x-cloak>{{ $rata_rata_genap ?? '-' }}</span>
                </span>
            </div>
        </div>

        {{-- Tombol Switch Semester --}}
        <div class="flex flex-row w-fit gap-1 bg-slate-100 p-1 rounded-lg border border-slate-200">
            <button type="button" x-on:click="semesterGanjil = true"
                :class="semesterGanjil ? 'bg-white text-blue-600 shadow-sm font-medium' : 'text-slate-600 hover:text-slate-900'"
                class="px-4 py-1.5 rounded-md text-sm transition-all">
                Ganjil
            </button>
            <button type="button" x-on:click="semesterGanjil = false"
                :class="!semesterGanjil ? 'bg-white text-blue-600 shadow-sm font-medium' : 'text-slate-600 hover:text-slate-900'"
                class="px-4 py-1.5 rounded-md text-sm transition-all">
                Genap
            </button>
        </div>

        {{-- ================= TABEL SEMESTER GANJIL ================= --}}
        <div x-show="semesterGanjil">
            @if ($nilaiData_ganjil->isEmpty())
                <div
                    class="bg-gray-50 border border-gray-300 rounded-lg flex flex-col items-center justify-center py-8 px-2">
                    <p class="text-sm text-gray-500">Data nilai semester Ganjil belum tersedia</p>
                </div>
            @else
                <div class="table-container">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>No</th>
                                <th>Mata Pelajaran</th>
                                <th>Nilai</th>
                                @if (!$isSiswaLoggedIn)
                                    <th>Aksi</th>
                                @endif
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($nilaiData_ganjil as $index => $item)
                                <tr class="hover:bg-slate-50">
                                    <td>{{ $loop->iteration }}</td>
                                    <td>{{ $item->mataPelajaran?->nama_mapel ?? '-' }}</td>
                                    <td>{{ $item->nilai_angka ?? ($item->nilai ?? '-') }}</td>
                                    @if (!$isSiswaLoggedIn)
                                        <td>
                                            <button type="button"
                                                @click="
                                                    showNilaiUpdateModal = true;
                                                    nilaiData = {{ Js::from($item) }};
                                                    nilaieditUrl = '{{ route('nilai-siswa.update', $item->id) }}';
                                                "
                                                class="p-1 bg-blue-50 hover:bg-blue-300 rounded-lg transition-all duration-100 ease-in-out active:scale-110 active:shadow-lg">
                                                <img src="{{ asset('Icon/Edit.svg') }}" alt="edit icon">
                                            </button>
                                        </td>
                                    @endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        {{-- ================= TABEL SEMESTER GENAP ================= --}}
        <div x-show="!semesterGanjil" x-cloak>
            @if ($nilaiData_genap->isEmpty())
                <div
                    class="bg-gray-50 border border-gray-300 rounded-lg flex flex-col items-center justify-center py-8 px-2">
                    <p class="text-sm text-gray-500">Data nilai semester Genap belum tersedia</p>
                </div>
            @else
                <div class="table-container">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>No</th>
                                <th>Mata Pelajaran</th>
                                <th>Nilai</th>
                                @if (!$isSiswaLoggedIn)
                                    <th>Aksi</th>
                                @endif
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($nilaiData_genap as $index => $item)
                                <tr class="hover:bg-slate-50">
                                    <td>{{ $loop->iteration }}</td>
                                    <td>{{ $item->mataPelajaran?->nama_mapel ?? '-' }}</td>
                                    <td>{{ $item->nilai_angka ?? ($item->nilai ?? '-') }}</td>
                                    @if (!$isSiswaLoggedIn)
                                        <td>
                                            <button type="button"
                                                @click="
                                                    showNilaiUpdateModal = true;
                                                    nilaiData = {{ Js::from($item) }};
                                                    nilaieditUrl = '{{ route('nilai-siswa.update', $item->id) }}';
                                                "
                                                class="p-1 bg-blue-50 hover:bg-blue-300 rounded-lg transition-all duration-100 ease-in-out active:scale-110 active:shadow-lg">
                                                <img src="{{ asset('Icon/Edit.svg') }}" alt="edit icon">
                                            </button>
                                        </td>
                                    @endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    @endif

</div>
