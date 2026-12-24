<x-app-layout title="Dashboard">
    <header class="flex flex-col py-6 px-8 border border-b-black sm:px-8">
        <h1 class="mainTitle">Dashboard</h1>
        <p class="subTitle">Pantau dan kelola aktivitas sistem</p>
    </header>

    <div class="flex flex-col gap-6 px-5 py-6 sm:px-8">
        @php
            $metrics = [
                ['label' => 'Total Siswa', 'value' => $TotalSiswa, 'unit' => 'siswa'],
                ['label' => 'Total Periode', 'value' => $TotalPeriode, 'unit' => 'periode'],
                ['label' => 'Total Kelas', 'value' => $TotalKelas, 'unit' => 'kelas'],
                ['label' => 'Mata Pelajaran', 'value' => $TotalMataPelajaran, 'unit' => 'mata pelajaran'],
            ];
        @endphp

        <section aria-label="Ringkasan sistem" class="grid grid-cols-2 gap-3 lg:grid-cols-4 lg:gap-4">
            @foreach ($metrics as $metric)
                <article
                    class="flex min-h-28 flex-col justify-between gap-2 rounded-lg border border-gray-200 bg-white p-4 sm:p-5">
                    <h2 class="text-sm font-medium text-gray-600">{{ $metric['label'] }}</h2>
                    <p class="flex flex-wrap items-baseline gap-x-2">
                        <span class="text-3xl font-semibold leading-none text-slate-900">{{ $metric['value'] }}</span>
                        <span class="text-sm text-gray-500">{{ $metric['unit'] }}</span>
                    </p>
                </article>
            @endforeach
        </section>

        <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
            <section aria-labelledby="latest-period-heading"
                class="flex flex-col gap-5 rounded-lg border border-gray-200 bg-white p-5 sm:p-6 lg:col-span-2">
                <div class="flex flex-row justify-between border-b border-gray-200 pb-4">

                    @if ($Periode)
                        <div class="flex flex-col">
                            <label class="subTitle">
                                Periode Terbaru
                            </label>
                            <h2 id="latest-period-heading" data-period-field="nama_periode"
                                class="text-xl font-semibold text-slate-900 sm:text-2xl">
                                {{ $Periode->nama_periode }}
                            </h2>

                        </div>
                    @else
                        <h2 id="latest-period-heading" class="text-xl font-semibold text-slate-900">
                            Belum ada periode
                        </h2>
                    @endif

                    <form id="periode-selector" action="{{ route('admin-dashboard') }}" method="GET"
                        class="flex flex-col gap-1.5 sm:flex-row sm:items-center sm:justify-between">
                        <div class="flex flex-row gap-4 w-fit">
                            <a href="{{ route('admin-periode-penjurusan.index') }}"
                                class="negative-primary-button w-fit">
                                Lihat lainnya
                            </a>
                            @if ($Periode)
                                <a href="{{ route('periode-penjurusan.show', ['id' => $Periode->id]) }}"
                                    class="primary-button w-fit" target="_blank" rel="noopener noreferrer">
                                    Lihat detail
                                </a>
                            @else
                                <span aria-disabled="true" class="primary-button w-fit cursor-not-allowed opacity-50">
                                    Lihat detail
                                </span>
                            @endif

                        </div>

                        <noscript>
                            <button type="submit" class="negative-primary-button sm:w-auto">Tampilkan</button>
                        </noscript>
                    </form>
                </div>

                @if ($Periode)
                    @php
                        $periodeDetails = [
                            'Tanggal buka' => [
                                'field' => 'tanggal_buka',
                                'value' => $Periode->tanggal_buka->translatedFormat('d F Y'),
                            ],
                            'Tanggal tutup' => [
                                'field' => 'tanggal_tutup',
                                'value' => $Periode->tanggal_tutup->translatedFormat('d F Y'),
                            ],
                            'Tahun ajaran' => ['field' => 'tahun_ajaran', 'value' => $Periode->tahun_ajaran],
                        ];
                    @endphp

                    <dl class="grid grid-cols-2 gap-x-4 gap-y-5">
                        @foreach ($periodeDetails as $label => $detail)
                            <div class="flex flex-col gap-1">
                                <dt class="text-sm text-gray-500">{{ $label }}</dt>
                                <dd class="font-semibold text-slate-900" data-period-field="{{ $detail['field'] }}">
                                    {{ $detail['value'] }}</dd>
                            </div>
                        @endforeach
                        <div class="flex flex-col items-start gap-1">
                            <dt class="text-sm text-gray-500">Status</dt>
                            <dd>
                                <span id="periode-status"
                                    class="{{ $Periode->is_active ? 'bg-emerald-50 text-emerald-700' : 'bg-gray-100 text-gray-600' }} rounded px-2 py-1 text-sm font-medium">
                                    {{ $Periode->is_active ? 'Aktif' : 'Tidak aktif' }}
                                </span>
                            </dd>
                        </div>
                    </dl>
                @else
                    <div class="flex flex-col items-start gap-3">
                        <p class="text-sm text-gray-600">Periode penjurusan belum terdaftar.</p>
                        <a href="{{ route('admin-periode-penjurusan.index') }}"
                            class="text-sm font-semibold text-slate-800 underline underline-offset-4 hover:text-slate-600">
                            Kelola periode
                        </a>
                    </div>
                @endif
            </section>

            <section aria-labelledby="templates-heading"
                class="flex flex-col gap-4 rounded-lg border border-gray-200 bg-white p-5 sm:p-6 h-fit ">
                <div>
                    <h2 id="templates-heading" class="text-lg font-semibold text-slate-900">Template Excel</h2>
                    <p class="mt-1 text-sm text-gray-500">Template impor nilai leger</p>
                </div>

                <div class="flex flex-col gap-2">
                    @foreach ([['label' => 'Semester Ganjil', 'file' => 'template_leger_nilai_ganjil.xlsx'], ['label' => 'Semester Genap', 'file' => 'template_leger_nilai_genap.xlsx']] as $template)
                        <a href="{{ asset('templates/' . $template['file']) }}" download
                            class="flex min-h-12 items-center justify-between gap-3 rounded-md border border-gray-200 px-3 py-2 text-sm font-medium text-slate-800 transition-colors hover:border-slate-400 hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-slate-500 focus:ring-offset-2">
                            <span>{{ $template['label'] }}</span>
                            <span class="text-gray-500">Unduh</span>
                        </a>
                    @endforeach
                </div>
            </section>
        </div>
    </div>
</x-app-layout>
