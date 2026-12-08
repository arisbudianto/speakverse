@extends('layouts.admin')

@section('content')
    @php
        $card = 'rounded-[28px] border border-slate-200 bg-white p-6 shadow-sm dark:border-white/10 dark:bg-white/[0.03]';
        $input = 'mt-1 w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm dark:border-white/10 dark:bg-slate-900';
    @endphp

    <div class="space-y-8">
        <div>
            <h1 class="text-3xl font-black">Download Log Proses Pembelajaran</h1>
            <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">
                Ekspor mentah seluruh proses belajar siswa ke satu file Excel (beberapa sheet):
                log interaksi kuis, submission pretest/posttest, latihan writing &amp; speaking,
                progress lesson, dan poin gamifikasi. Kosongkan filter untuk mengambil semua data.
            </p>
        </div>

        <div class="{{ $card }}">
            <form method="GET" action="{{ route('admin.learning-logs.export') }}" class="space-y-5">
                <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
                    <div>
                        <label class="block text-xs font-bold uppercase text-slate-500">Sekolah</label>
                        <select name="school" class="{{ $input }}">
                            <option value="">Semua sekolah</option>
                            @foreach ($schools as $s)
                                <option value="{{ $s }}" @selected($filters['school'] === $s)>{{ $s }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div>
                        <label class="block text-xs font-bold uppercase text-slate-500">Kelas</label>
                        <select name="grade" class="{{ $input }}">
                            <option value="">Semua tingkat</option>
                            @foreach (['X', 'XI', 'XII'] as $g)
                                <option value="{{ $g }}" @selected($filters['grade'] === $g)>Kelas {{ $g }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div>
                        <label class="block text-xs font-bold uppercase text-slate-500">Paralel</label>
                        <select name="parallel" class="{{ $input }}">
                            <option value="">Semua paralel</option>
                            @foreach (['A', 'B', 'C', 'D'] as $p)
                                <option value="{{ $p }}" @selected($filters['parallel'] === $p)>{{ $p }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div>
                        <label class="block text-xs font-bold uppercase text-slate-500">Dari tanggal</label>
                        <input type="date" name="date_from" value="{{ $filters['date_from'] }}" class="{{ $input }}">
                    </div>

                    <div>
                        <label class="block text-xs font-bold uppercase text-slate-500">Sampai tanggal</label>
                        <input type="date" name="date_to" value="{{ $filters['date_to'] }}" class="{{ $input }}">
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-3">
                    <button type="submit"
                        class="rounded-2xl bg-cyan-500 px-5 py-3 text-sm font-bold text-white hover:bg-cyan-600">
                        ⬇️ Download Log (Excel)
                    </button>
                    <span class="text-xs text-slate-500 dark:text-slate-400">
                        Setiap sheet dibatasi maksimum 50.000 baris. Kalau datanya lebih banyak, persempit
                        filter tanggal/sekolah/kelas supaya tidak ada yang terpotong.
                    </span>
                </div>
            </form>
        </div>

        <div class="{{ $card }} space-y-3">
            <h2 class="text-lg font-black">Isi file yang akan diunduh</h2>
            <ul class="space-y-2 text-sm text-slate-600 dark:text-slate-300">
                <li><span class="font-bold">Log Interaksi Kuis</span> — tiap aksi siswa per soal (mulai, pilih jawaban, revisi, minta hint, submit) dari modul interaction logger.</li>
                <li><span class="font-bold">Log Bantuan Scaffolding</span> — satu baris per respons bantuan (teks hint/pertanyaan Socratic, sumber rule/llm, level), dengan jawaban siswa sebelum &amp; sesudah bantuan. Lihat catatan "Jenis Baris" dan "Sumber" di sheet ini sebelum menghitung jumlah interaksi/panggilan LLM — ada nuansa cache dan multi-baris per rangkaian Socratic yang perlu diperhatikan (lihat komentar di LearningLogExportController::sheetScaffoldingLog()).</li>
                <li><span class="font-bold">Submission PrePost</span> &amp; <span class="font-bold">Jawaban PrePost Detail</span> — hasil pretest/posttest writing &amp; speaking, termasuk skor rubric dan feedback per soal.</li>
                <li><span class="font-bold">Latihan Writing</span> &amp; <span class="font-bold">Latihan Speaking</span> — jawaban latihan per lesson (bukan pretest/posttest) beserta skor dan feedback AI.</li>
                <li><span class="font-bold">Progress Lesson</span> — status selesai/belum tiap lesson per siswa.</li>
                <li><span class="font-bold">Poin Gamifikasi</span> — riwayat perolehan XP/koin dan alasannya.</li>
                <li><span class="font-bold">Ringkasan</span> — filter yang dipakai dan jumlah baris tiap sheet.</li>
            </ul>
            <p class="text-xs text-slate-500 dark:text-slate-400">
                Ini ekspor data mentah untuk kebutuhan admin (bukan ekspor riset yang pseudonim/perlu
                persetujuan siswa). Untuk itu, gunakan menu Analitik Lanjutan → Ekspor Riset.
            </p>
        </div>
    </div>
@endsection
