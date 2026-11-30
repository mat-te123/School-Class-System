<x-app-layout title="Tiebreaker Hasil Seleksi">
    @php
        $mapelOptions = $mapels->map(fn ($m) => [
            'id' => $m->id,
            'nama_mapel' => $m->nama_mapel,
            'kode_mapel' => $m->kode_mapel,
        ])->values();
    @endphp

    <div x-data="{
        activeTab: @js(session('active_tab', request('tab', 'cases'))),
        rules: @js(collect($rules)->where('type', 'mapel')->values()),
        mapels: @js($mapelOptions),
        newMapelId: @js($mapels->first()?->id ?? ''),
        newRuleBobot: 50,
        showResolveModal: false,
        resolvePaketId: '',
        resolvePaketName: '',
        resolveWinnerId: '',
        resolveWinnerName: '',
        resolveLoserId: '',
        resolveLosers: [],
        moveUp(index) {
            if (index <= 0) return;
            const temp = this.rules[index - 1];
            this.rules[index - 1] = this.rules[index];
            this.rules[index] = temp;
        },
        moveDown(index) {
            if (index >= this.rules.length - 1) return;
            const temp = this.rules[index + 1];
            this.rules[index + 1] = this.rules[index];
            this.rules[index] = temp;
        },
        removeRule(index) {
            if (this.rules.length <= 1) return;
            this.rules.splice(index, 1);
        },
        addRule() {
            if (!this.newMapelId) return;
            const exists = this.rules.some(r => r.type === 'mapel' && r.mapel_id === this.newMapelId);
            if (exists) return;
            this.rules.push({ type: 'mapel', mapel_id: this.newMapelId, bobot: Number(this.newRuleBobot) || 0 });
        },
        totalBobot() {
            return this.rules
                .filter(r => r.type !== 'tanggal_submit')
                .reduce((sum, r) => sum + Math.round((Number(r.bobot) || 0) * 100), 0) / 100;
        },
        ruleLabel(rule) {
            if (rule.type === 'mapel') {
                const found = this.mapels.find(m => m.id === rule.mapel_id);
                return found ? 'Nilai Mapel: ' + found.nama_mapel : 'Nilai Mapel Tertentu';
            }
            if (rule.type === 'tiebreaker_default') return 'Total Nilai Mapel Tiebreaker Default';
            if (rule.type === 'rata_6_mapel') return 'Rata-rata 6 Mapel Utama';
            if (rule.type === 'tanggal_submit') return 'Waktu Submit Pendaftaran Terawal';
            return rule.type;
        },
        openResolve(paketId, paketName, winnerId, winnerName, losers) {
            this.resolvePaketId = paketId;
            this.resolvePaketName = paketName;
            this.resolveWinnerId = winnerId;
            this.resolveWinnerName = winnerName;
            this.resolveLosers = losers;
            this.resolveLoserId = losers.length ? losers[0].siswa_id : '';
            this.showResolveModal = true;
        }
    }" @keydown.escape.window="showResolveModal = false" class="flex flex-1 flex-col">

        <div class="flex flex-row items-end justify-between border border-b-black px-8 py-6">
            <div class="flex flex-col">
                <div class="flex flex-row items-center gap-2">
                    <h1 class="mainTitle">Tiebreaker Nilai Sama</h1>
                    @if ($periode->is_hasil_final)
                        <span class="rounded-lg bg-purple-50 px-3 py-1 text-sm font-medium text-purple-600">
                            Final (Terkunci)
                        </span>
                    @else
                        <span class="rounded-lg bg-amber-50 px-3 py-1 text-sm font-medium text-amber-600">
                            Draft / Dapat Diubah
                        </span>
                    @endif
                </div>
                <span class="subTitle">
                    Periode {{ $periode->nama_periode }} — Atur prioritas pemecah nilai sama dan tinjau kandidat di batas kuota kelas
                </span>
            </div>
        </div>

        <div class="flex flex-col gap-6 px-8 py-6">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <a href="{{ route('admin.hasil-penjurusan.index', ['periode_id' => $periode->id]) }}" class="back-button">
                    Kembali ke Hasil Seleksi
                </a>

                <div class="flex gap-2">
                    <button type="button" @click="activeTab = 'cases'"
                        :class="activeTab === 'cases' ? 'bg-blue-600 text-white border-blue-600' : 'bg-white text-gray-700 border-gray-300'"
                        class="rounded-lg border px-4 py-2 text-sm font-medium">
                        Kasus Nilai Sama ({{ count($tieCases) }})
                    </button>
                    <button type="button" @click="activeTab = 'rules'"
                        :class="activeTab === 'rules' ? 'bg-blue-600 text-white border-blue-600' : 'bg-white text-gray-700 border-gray-300'"
                        class="rounded-lg border px-4 py-2 text-sm font-medium">
                        Konfigurasi Aturan Tiebreaker
                    </button>
                </div>
            </div>

            {{-- Tab 1: Kasus Nilai Sama di Batas Kuota --}}
            <div x-show="activeTab === 'cases'" class="flex flex-col gap-6">
                <div class="flex flex-row flex-wrap gap-4">
                    <div class="flex w-fit flex-col gap-1 rounded-lg border border-gray-300 bg-gray-50 p-4">
                        <div class="flex flex-col border-l border-green-600 px-4">
                            <span class="text-sm font-medium text-gray-500">Kelas dengan Kasus Tie</span>
                            <span class="text-lg font-semibold">{{ count($tieCases) }} kelas</span>
                        </div>
                    </div>
                    <div class="flex w-fit flex-col gap-1 rounded-lg border border-gray-300 bg-gray-50 p-4">
                        <div class="flex flex-col border-l border-blue-600 px-4">
                            <span class="text-sm font-medium text-gray-500">Total Kandidat di Batas Kuota</span>
                            <span class="text-lg font-semibold">{{ collect($tieCases)->sum(fn ($c) => count($c['candidates'])) }} siswa</span>
                        </div>
                    </div>
                </div>

                @if (empty($tieCases))
                    <div class="flex flex-col items-center justify-center rounded-lg border border-gray-300 bg-gray-50 px-4 py-12 text-center">
                        <h2 class="mainTitle text-lg">Tidak ada kasus nilai sama di batas kuota</h2>
                        <p class="subTitle mt-1 text-sm">
                            Semua slot kelas pada periode ini terisi tanpa bentrok skor di garis batas kuota.
                        </p>
                    </div>
                @else
                    @foreach ($tieCases as $case)
                        @php
                            $lolosCandidates = collect($case['candidates'])->where('status_saat_ini', 'lolos')->values()->all();
                        @endphp
                        <section class="flex flex-col gap-4 rounded-lg border border-gray-300 bg-white p-5">
                            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-gray-200 pb-3">
                                <div>
                                    <h2 class="text-lg font-semibold text-gray-900">
                                        {{ $case['nama_menu'] }}
                                        @if ($case['rumpun'])
                                            <span class="text-sm font-normal text-gray-500">({{ $case['rumpun'] }})</span>
                                        @endif
                                    </h2>
                                    <p class="text-sm text-gray-600">
                                        Kuota: {{ $case['terisi'] }} / {{ $case['kuota_kapasitas'] }} ·
                                        Skor Batas (Cut-off): <strong>{{ $case['cutoff_score'] }}</strong> ·
                                        Slot Diperebutkan: <strong>{{ $case['slots_contested'] }}</strong>
                                    </p>
                                </div>
                            </div>

                            <div class="table-container">
                                <table class="data-table">
                                    <thead>
                                        <tr>
                                            <th>Nama Siswa</th>
                                            <th>NISN</th>
                                            <th>Pilihan ke</th>
                                            <th>Skor Utama</th>
                                            <th>Skor Tiebreaker</th>
                                            <th>Rata 6 Mapel</th>
                                            <th>Waktu Submit</th>
                                            <th>Status</th>
                                            <th>Keterangan</th>
                                            @if (!$periode->is_hasil_final)
                                                <th>Aksi</th>
                                            @endif
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($case['candidates'] as $cand)
                                            <tr>
                                                <td class="font-medium">{{ $cand['nama_lengkap'] }}</td>
                                                <td>{{ $cand['nisn'] }}</td>
                                                <td>{{ $cand['urutan_pilihan'] }}</td>
                                                <td class="font-semibold">{{ $cand['skor_penempatan'] }}</td>
                                                <td>{{ $cand['tiebreaker_score'] }}</td>
                                                <td>{{ $cand['rata_6_mapel'] }}</td>
                                                <td>{{ $cand['tanggal_submit'] }}</td>
                                                <td>
                                                    @if ($cand['status_saat_ini'] === 'lolos')
                                                        <span class="status-badge status-badge-success">Lolos</span>
                                                    @else
                                                        <span class="status-badge status-badge-danger">Tergeser</span>
                                                    @endif
                                                </td>
                                                <td class="text-xs text-gray-600">
                                                    {{ $cand['tiebreaker_reason'] ?? '-' }}
                                                </td>
                                                @if (!$periode->is_hasil_final)
                                                    <td>
                                                        @if ($cand['status_saat_ini'] === 'tergeser' && !empty($lolosCandidates))
                                                            <button type="button"
                                                                @click="openResolve(@js($case['paket_id']), @js($case['nama_menu']), @js($cand['siswa_id']), @js($cand['nama_lengkap']), @js($lolosCandidates))"
                                                                class="primary-button px-3 py-1 text-xs whitespace-nowrap">
                                                                Menangkan Slot
                                                            </button>
                                                        @else
                                                            <span class="text-xs text-gray-400">-</span>
                                                        @endif
                                                    </td>
                                                @endif
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </section>
                    @endforeach
                @endif
            </div>

            {{-- Tab 2: Konfigurasi Aturan Tiebreaker --}}
            <div x-show="activeTab === 'rules'" x-cloak class="flex flex-col gap-5 rounded-lg border border-gray-300 bg-white p-6">
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <h2 class="text-lg font-semibold text-gray-900">
                            Pengaturan Aturan &amp; Bobot Tiebreaker
                            @if ($selectedPaket)
                                <span class="text-blue-700">— {{ $selectedPaket->nama_menu }}</span>
                            @else
                                <span class="text-gray-500">— Default Periode</span>
                            @endif
                        </h2>
                        <p class="text-sm text-gray-600">
                            Atur prioritas atau bobot nilai (%) pemecah nilai sama secara global (Default Periode) atau khusus per kelas seleksi.
                        </p>
                    </div>

                    <form method="GET" action="{{ route('admin.hasil-penjurusan.tiebreaker') }}" class="flex items-center gap-2">
                        <input type="hidden" name="periode_id" value="{{ $periode->id }}">
                        <input type="hidden" name="tab" value="rules">
                        <label for="target-paket" class="text-xs font-medium text-gray-600 whitespace-nowrap">Target Pengaturan:</label>
                        <select id="target-paket" name="paket_id" onchange="this.form.submit()" class="select-primary text-sm">
                            <option value="">Default Periode (Semua Kelas)</option>
                            @foreach ($pakets as $p)
                                <option value="{{ $p->id }}" @selected($selectedPaket?->id === $p->id)>
                                    {{ $p->nama_menu }} {{ !empty($p->tiebreaker_rules) ? '(Aturan Khusus)' : '(Ikut Periode)' }}
                                </option>
                            @endforeach
                        </select>
                    </form>
                </div>

                @if ($selectedPaket)
                    <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border px-4 py-3 text-sm {{ $isCustomPaketRule ? 'border-blue-200 bg-blue-50 text-blue-900' : 'border-gray-200 bg-gray-50 text-gray-700' }}">
                        <span>
                            @if ($isCustomPaketRule)
                                Kelas <strong>{{ $selectedPaket->nama_menu }}</strong> menggunakan <strong>aturan tiebreaker khusus</strong>.
                            @else
                                Kelas <strong>{{ $selectedPaket->nama_menu }}</strong> saat ini mengikuti <strong>aturan default periode</strong>. Simpan perubahan di bawah untuk membuat aturan khusus kelas ini.
                            @endif
                        </span>
                        @if ($isCustomPaketRule && !$periode->is_hasil_final)
                            <form method="POST" action="{{ route('admin.hasil-penjurusan.tiebreaker.rules') }}">
                                @csrf
                                @method('PUT')
                                <input type="hidden" name="periode_id" value="{{ $periode->id }}">
                                <input type="hidden" name="paket_id" value="{{ $selectedPaket->id }}">
                                <input type="hidden" name="reset_to_periode" value="1">
                                <input type="hidden" name="recalculate" value="1">
                                <button type="submit" class="rounded-lg border border-blue-300 bg-white px-3 py-1 text-xs font-medium text-blue-700 hover:bg-blue-100">
                                    Reset ke Default Periode
                                </button>
                            </form>
                        @endif
                    </div>
                @endif

                <form method="POST" action="{{ route('admin.hasil-penjurusan.tiebreaker.rules') }}" class="flex flex-col gap-4">
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="periode_id" value="{{ $periode->id }}">
                    <input type="hidden" name="mode" value="weighted">
                    @if ($selectedPaket)
                        <input type="hidden" name="paket_id" value="{{ $selectedPaket->id }}">
                    @endif

                    @if ($periode->is_hasil_final)
                        <div class="rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                            Hasil seleksi periode ini sudah <strong>Final (Terkunci)</strong>. Buka finalisasi terlebih dahulu di halaman Hasil Seleksi jika ingin mengubah aturan bobot tiebreaker.
                        </div>
                    @endif

                    <div class="flex flex-col gap-2">
                        <template x-for="(rule, index) in rules" :key="index">
                            <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-gray-200 bg-gray-50 px-4 py-3">
                                <div class="flex items-center gap-3">
                                    <span class="flex size-7 items-center justify-center rounded-full bg-blue-100 text-xs font-bold text-blue-700"
                                        x-text="index + 1"></span>
                                    <span class="text-sm font-medium text-gray-800" x-text="ruleLabel(rule)"></span>
                                    <input type="hidden" :name="'rules[' + index + '][type]'" :value="rule.type">
                                    <template x-if="rule.type === 'mapel'">
                                        <input type="hidden" :name="'rules[' + index + '][mapel_id]'" :value="rule.mapel_id">
                                    </template>
                                </div>
                                <div class="flex items-center gap-2">
                                    <label class="flex items-center gap-1 text-xs font-medium text-gray-700">
                                        <span>Bobot (%)</span>
                                        <input type="number" min="0" max="100" step="0.01"
                                            :name="'rules[' + index + '][bobot]'"
                                            x-model.number="rule.bobot"
                                            @disabled($periode->is_hasil_final)
                                            class="w-24 rounded-lg border border-gray-300 bg-white px-2 py-1 text-sm">
                                    </label>
                                    @if (!$periode->is_hasil_final)
                                        <div class="flex items-center gap-1">
                                            <button type="button" @click="moveUp(index)" :disabled="index === 0"
                                                class="rounded border border-gray-300 bg-white px-2 py-1 text-xs hover:bg-gray-100 disabled:opacity-40">
                                                Naik
                                            </button>
                                            <button type="button" @click="moveDown(index)" :disabled="index === rules.length - 1"
                                                class="rounded border border-gray-300 bg-white px-2 py-1 text-xs hover:bg-gray-100 disabled:opacity-40">
                                                Turun
                                            </button>
                                            <button type="button" @click="removeRule(index)" :disabled="rules.length <= 1"
                                                class="rounded border border-red-200 bg-red-50 px-2 py-1 text-xs text-red-700 hover:bg-red-100 disabled:opacity-40">
                                                Hapus
                                            </button>
                                        </div>
                                    @endif
                                </div>
                            </div>
                        </template>
                    </div>

                    <div class="flex items-center justify-between rounded-lg bg-slate-100 px-4 py-2 text-sm font-medium">
                        <span>Total Bobot Tiebreaker</span>
                        <span :class="totalBobot() === 100 ? 'text-green-700' : 'text-amber-700'">
                            <span x-text="totalBobot()"></span>%
                            <span x-text="totalBobot() === 100 ? '· Lengkap' : '· (Akan dinormalisasi ke 100%)'"></span>
                        </span>
                    </div>

                    @if (!$periode->is_hasil_final)
                        <div class="flex flex-wrap items-end gap-3 rounded-lg border border-dashed border-gray-300 p-4">
                            <div class="flex flex-col gap-1">
                                <label for="new-tiebreaker-mapel" class="text-xs font-medium text-gray-600">Pilih Mata Pelajaran</label>
                                <select id="new-tiebreaker-mapel" x-model="newMapelId" class="select-primary text-sm">
                                    @foreach ($mapels as $m)
                                        <option value="{{ $m->id }}">{{ $m->nama_mapel }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="flex flex-col gap-1">
                                <label for="new-tiebreaker-bobot" class="text-xs font-medium text-gray-600">Bobot (%)</label>
                                <input id="new-tiebreaker-bobot" type="number" min="0" max="100" step="0.01" x-model.number="newRuleBobot"
                                    class="w-24 rounded-lg border border-gray-300 px-3 py-2 text-sm">
                            </div>
                            <button type="button" @click="addRule()" class="negative-primary-button w-fit">
                                + Tambah Mapel
                            </button>
                        </div>

                        <label class="flex items-center gap-2 text-sm text-gray-700">
                            <input type="checkbox" name="recalculate" value="1" checked class="accent-blue-600">
                            <span>Hitung ulang penempatan siswa otomatis setelah menyimpan aturan</span>
                        </label>

                        <div class="flex justify-end">
                            <button type="submit" class="primary-button w-fit">
                                Simpan Aturan Tiebreaker
                            </button>
                        </div>
                    @endif
                </form>
            </div>
        </div>

        {{-- Modal Resolusi Manual --}}
        <div x-show="showResolveModal" x-cloak x-transition.opacity
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 px-4"
            @click.self="showResolveModal = false">
            <section role="dialog" aria-modal="true" class="w-full max-w-lg rounded-lg bg-white p-6 shadow-xl" @click.stop>
                <div class="flex items-start justify-between gap-4">
                    <div>
                        <h2 class="text-lg font-semibold">Resolusi Manual Tiebreaker</h2>
                        <p class="mt-1 text-sm text-gray-600">
                            Tempatkan <strong x-text="resolveWinnerName"></strong> ke kelas <strong x-text="resolvePaketName"></strong> dengan menggantikan salah satu penghuni slot batas kuota.
                        </p>
                    </div>
                    <button type="button" class="text-2xl leading-none text-gray-500" @click="showResolveModal = false">&times;</button>
                </div>

                <form method="POST" action="{{ route('admin.hasil-penjurusan.tiebreaker.resolve') }}" class="mt-4 flex flex-col gap-4">
                    @csrf
                    <input type="hidden" name="periode_id" value="{{ $periode->id }}">
                    <input type="hidden" name="paket_id" :value="resolvePaketId">
                    <input type="hidden" name="winner_siswa_id" :value="resolveWinnerId">

                    <div class="flex flex-col gap-1">
                        <label for="resolve-loser" class="text-sm font-medium text-gray-700">Siswa yang digeser dari batas kuota</label>
                        <select id="resolve-loser" name="loser_siswa_id" x-model="resolveLoserId" required class="select-primary text-sm">
                            <template x-for="loser in resolveLosers" :key="loser.siswa_id">
                                <option :value="loser.siswa_id" x-text="loser.nama_lengkap + ' (NISN: ' + loser.nisn + ')'"></option>
                            </template>
                        </select>
                    </div>

                    <div class="flex flex-col gap-1">
                        <label for="resolve-catatan" class="text-sm font-medium text-gray-700">Catatan / Alasan Perubahan</label>
                        <textarea id="resolve-catatan" name="catatan_perubahan" rows="3" required
                            placeholder="Contoh: Prestasi akademik bidang terkait lebih unggul..."
                            class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm"></textarea>
                    </div>

                    <div class="flex justify-end gap-2">
                        <button type="button" @click="showResolveModal = false"
                            class="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-700 hover:bg-gray-50">
                            Batal
                        </button>
                        <button type="submit" class="primary-button w-fit">
                            Simpan Keputusan
                        </button>
                    </div>
                </form>
            </section>
        </div>
    </div>
</x-app-layout>
