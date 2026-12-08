<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\LearningAnalytics\AccessLog;
use App\Support\SimpleXlsxWriter;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Download Log — ekspor mentah seluruh proses belajar siswa ke satu
 * file Excel (banyak sheet), untuk kebutuhan operasional admin
 * (bukan ekspor riset yang pseudonim/consent-gated — lihat
 * LearningAnalyticsResearchController untuk itu).
 *
 * Sheet yang diekspor:
 * 1. Log Interaksi Kuis   — learning_events (Modul 1 Interaction Logger)
 * 2. Log Bantuan Scaffolding — learning_events event_type=hint_request,
 *    satu baris per respons bantuan (lihat sheetScaffoldingLog() untuk
 *    definisi "interaksi" dan kenapa jumlah source=llm adalah PERKIRAAN,
 *    bukan angka pasti pemanggilan API — cache lintas-siswa di
 *    ScaffoldingEngine tidak tercatat eksplisit di DB manapun).
 * 3. Submission Pretest/Posttest — assessment_submissions (writing & speaking)
 * 4. Jawaban Pretest/Posttest (Detail) — assessment_answers
 * 5. Latihan Writing (Lesson) — writing_submissions
 * 6. Latihan Speaking (Lesson) — speaking_submissions
 * 7. Progress Lesson — user_lesson_progress
 * 8. Poin & Badge (Gamifikasi) — gamification_transactions
 * 9. Ringkasan — metadata filter & jumlah baris tiap sheet
 */
class LearningLogExportController extends Controller
{
    /** Batas baris per sheet supaya tidak membebani memori/waktu hosting bersama. */
    private const MAX_ROWS = 50000;

    public function index(): View
    {
        return view('admin.learning-logs.index', [
            'schools' => array_keys(config('schools', [])),
            'filters' => [
                'school' => request('school', ''),
                'grade' => request('grade', ''),
                'parallel' => request('parallel', ''),
                'date_from' => request('date_from', ''),
                'date_to' => request('date_to', ''),
            ],
        ]);
    }

    public function export(Request $request)
    {
        $v = $request->validate([
            'school' => ['nullable', 'string'],
            'grade' => ['nullable', Rule::in(['X', 'XI', 'XII'])],
            'parallel' => ['nullable', Rule::in(['A', 'B', 'C', 'D'])],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
        ]);

        $school = $v['school'] ?? null ?: null;
        $grade = $v['grade'] ?? null ?: null;
        $parallel = $v['parallel'] ?? null ?: null;
        $from = ! empty($v['date_from']) ? Carbon::parse($v['date_from'])->startOfDay() : null;
        $to = ! empty($v['date_to']) ? Carbon::parse($v['date_to'])->endOfDay() : null;

        // Hanya batasi ke siswa tertentu kalau memang difilter; kalau
        // tidak, full dump semua user (konsisten dengan pilihan
        // "full dump" ketika filter dikosongkan).
        $studentIds = null;
        if ($school || $grade || $parallel) {
            $studentIds = User::query()
                ->when($school, fn ($q) => $q->where('school', $school))
                ->when($grade, fn ($q) => $q->where('grade', $grade))
                ->when($parallel, fn ($q) => $q->where('parallel', $parallel))
                ->pluck('id')
                ->all();
        }

        $sheets = [];
        $sheets[] = $this->sheetInteractionLog($studentIds, $from, $to);
        $sheets[] = $this->sheetScaffoldingLog($studentIds, $from, $to);
        $sheets[] = $this->sheetAssessmentSubmissions($studentIds, $from, $to);
        $sheets[] = $this->sheetAssessmentAnswers($studentIds, $from, $to);
        $sheets[] = $this->sheetWritingPractice($studentIds, $from, $to);
        $sheets[] = $this->sheetSpeakingPractice($studentIds, $from, $to);
        $sheets[] = $this->sheetLessonProgress($studentIds, $from, $to);
        $sheets[] = $this->sheetGamification($studentIds, $from, $to);

        $meta = [
            ['Dibuat oleh', auth()->user()->name ?? '-'],
            ['Waktu ekstraksi', now()->toDateTimeString()],
            ['Filter sekolah', $school ?: 'Semua sekolah'],
            ['Filter kelas', $grade ?: 'Semua tingkat'],
            ['Filter paralel', $parallel ?: 'Semua paralel'],
            ['Filter tanggal dari', $from?->toDateString() ?: '-'],
            ['Filter tanggal sampai', $to?->toDateString() ?: '-'],
        ];
        foreach ($sheets as $sh) {
            $note = $sh['truncated']
                ? "{$sh['total']} baris (DIPOTONG ke " . self::MAX_ROWS . '; persempit filter untuk ambil semua)'
                : "{$sh['total']} baris";
            $meta[] = ['Jumlah baris — ' . $sh['name'], $note];
        }

        AccessLog::record('export_learning_logs', null, [
            'school' => $school, 'grade' => $grade, 'parallel' => $parallel,
            'date_from' => $v['date_from'] ?? null, 'date_to' => $v['date_to'] ?? null,
            'rows' => array_map(fn ($s) => $s['total'], $sheets),
        ]);

        $exportSheets = array_map(fn ($s) => ['name' => $s['name'], 'headers' => $s['headers'], 'rows' => $s['rows']], $sheets);
        $exportSheets[] = ['name' => 'Ringkasan', 'headers' => ['Keterangan', 'Nilai'], 'rows' => $meta];

        $stamp = now()->format('Ymd-His');

        return SimpleXlsxWriter::downloadSheets("log-pembelajaran-speakverse-{$stamp}.xlsx", $exportSheets);
    }

    /**
     * @param  int[]|null  $studentIds
     * @return array{name:string,headers:list<string>,rows:list<array>,total:int,truncated:bool}
     */
    private function sheetInteractionLog(?array $studentIds, ?Carbon $from, ?Carbon $to): array
    {
        $base = DB::table('learning_events as le')
            ->leftJoin('users as u', 'u.id', '=', 'le.user_id')
            ->leftJoin('lessons as l', 'l.id', '=', 'le.lesson_id')
            ->when($studentIds !== null, fn ($q) => $q->whereIn('le.user_id', $studentIds))
            ->when($from, fn ($q) => $q->where('le.created_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('le.created_at', '<=', $to));

        $total = (clone $base)->count();

        $rows = $base->orderBy('le.id')->limit(self::MAX_ROWS)->get([
            'le.id', 'le.created_at', 'u.name as nama', 'u.school', 'u.grade', 'u.parallel',
            'le.quiz_session_id', 'l.title as lesson_title', 'le.skill', 'le.event_type',
            'le.question_id', 'le.selected_answer', 'le.is_correct', 'le.hint_level_shown',
            'le.response_ms', 'le.attempt_no', 'le.error_code', 'le.error_confidence', 'le.classifier',
        ])->map(fn ($r) => [
            $r->id, (string) $r->created_at, $r->nama, $r->school, $r->grade, $r->parallel,
            $r->quiz_session_id, $r->lesson_title, $r->skill, $r->event_type,
            $r->question_id, $r->selected_answer, $this->yn($r->is_correct), $r->hint_level_shown,
            $r->response_ms, $r->attempt_no, $r->error_code, $r->error_confidence, $r->classifier,
        ])->all();

        return [
            'name' => 'Log Interaksi Kuis',
            'headers' => ['ID', 'Waktu', 'Nama Siswa', 'Sekolah', 'Kelas', 'Paralel', 'Sesi Kuis', 'Lesson', 'Skill', 'Tipe Event', 'ID Soal', 'Jawaban Dipilih', 'Benar?', 'Level Hint', 'Response (ms)', 'Percobaan ke-', 'Kode Error', 'Confidence Error', 'Classifier'],
            'rows' => $rows, 'total' => $total, 'truncated' => $total > self::MAX_ROWS,
        ];
    }

    /**
     * Log Bantuan Scaffolding — satu baris per event hint_request.
     *
     * CATATAN DEFINISI "INTERAKSI" (penting untuk rekonsiliasi angka
     * proposal — lihat ScaffoldingEngine & InteractionLogger):
     * - Kolom 'Jenis Baris' membedakan hint_text_shown (level 1-2),
     *   socratic_question_shown (level 3, 1 baris per langkah),
     *   socratic_mini_answer (jawaban mini siswa, BUKAN bantuan baru),
     *   dan socratic_complete (penanda selesai, tanpa konten baru).
     *   Kalau mau hitung "jumlah interaksi scaffolding" tanpa overcount
     *   rangkaian Socratic, filter ke 'hint_text_shown' ATAU
     *   'socratic_question_shown' saja.
     * - Kolom 'Sumber' (rule/llm) menandai apakah ScaffoldingEngine
     *   memakai LLM atau fallback template. ScaffoldingEngine meng-
     *   cache hasil per (soal+level+error_code+band CEFR) LINTAS
     *   SISWA selama siswa itu belum pernah dapat hint teks untuk
     *   soal itu — cache hit TIDAK dibedakan dari pemanggilan API
     *   baru di kolom manapun. Jadi jumlah baris 'llm' adalah PERKIRAAN
     *   batas atas, bukan jumlah pasti pemanggilan API ke provider LLM.
     * - 'Jawaban Sebelum Bantuan' & 'Jawaban/Tindakan Sesudah' diambil
     *   dari event select/revise terdekat sebelum/sesudah baris hint
     *   ini pada (quiz_session_id, question_id) yang sama.
     */
    private function sheetScaffoldingLog(?array $studentIds, ?Carbon $from, ?Carbon $to): array
    {
        $priorAnswer = function ($q) {
            $q->select('pe.selected_answer')
                ->from('learning_events as pe')
                ->whereColumn('pe.quiz_session_id', 'h.quiz_session_id')
                ->whereColumn('pe.question_id', 'h.question_id')
                ->whereIn('pe.event_type', ['select', 'revise'])
                ->whereColumn('pe.created_at', '<=', 'h.created_at')
                ->orderByDesc('pe.id')->limit(1);
        };
        $priorCorrect = function ($q) {
            $q->select('pe.is_correct')
                ->from('learning_events as pe')
                ->whereColumn('pe.quiz_session_id', 'h.quiz_session_id')
                ->whereColumn('pe.question_id', 'h.question_id')
                ->whereIn('pe.event_type', ['select', 'revise'])
                ->whereColumn('pe.created_at', '<=', 'h.created_at')
                ->orderByDesc('pe.id')->limit(1);
        };
        $nextAnswer = function ($q) {
            $q->select('ne.selected_answer')
                ->from('learning_events as ne')
                ->whereColumn('ne.quiz_session_id', 'h.quiz_session_id')
                ->whereColumn('ne.question_id', 'h.question_id')
                ->whereIn('ne.event_type', ['select', 'revise'])
                ->whereColumn('ne.created_at', '>', 'h.created_at')
                ->orderBy('ne.id')->limit(1);
        };
        $nextCorrect = function ($q) {
            $q->select('ne.is_correct')
                ->from('learning_events as ne')
                ->whereColumn('ne.quiz_session_id', 'h.quiz_session_id')
                ->whereColumn('ne.question_id', 'h.question_id')
                ->whereIn('ne.event_type', ['select', 'revise'])
                ->whereColumn('ne.created_at', '>', 'h.created_at')
                ->orderBy('ne.id')->limit(1);
        };

        $base = DB::table('learning_events as h')
            ->leftJoin('users as u', 'u.id', '=', 'h.user_id')
            ->leftJoin('lessons as l', 'l.id', '=', 'h.lesson_id')
            ->where('h.event_type', 'hint_request')
            ->when($studentIds !== null, fn ($q) => $q->whereIn('h.user_id', $studentIds))
            ->when($from, fn ($q) => $q->where('h.created_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('h.created_at', '<=', $to));

        $total = (clone $base)->count();

        $rows = $base->orderBy('h.id')->limit(self::MAX_ROWS)
            ->addSelect([
                'h.id', 'h.created_at', 'u.id as user_id', 'u.name as nama', 'u.school', 'u.grade', 'u.parallel',
                'h.quiz_session_id', 'l.title as lesson_title', 'h.skill', 'h.question_id', 'h.hint_level_shown',
                DB::raw("JSON_UNQUOTE(JSON_EXTRACT(h.payload, '$.type')) as jenis_baris"),
                DB::raw("JSON_UNQUOTE(JSON_EXTRACT(h.payload, '$.source')) as sumber"),
                DB::raw("JSON_UNQUOTE(JSON_EXTRACT(h.payload, '$.hint_text')) as hint_text"),
                DB::raw("JSON_UNQUOTE(JSON_EXTRACT(h.payload, '$.question_text')) as socratic_question_text"),
                DB::raw("JSON_UNQUOTE(JSON_EXTRACT(h.payload, '$.step')) as socratic_step"),
                DB::raw("JSON_UNQUOTE(JSON_EXTRACT(h.payload, '$.answer')) as socratic_mini_answer"),
                'prior_answer' => $priorAnswer,
                'prior_correct' => $priorCorrect,
                'next_answer' => $nextAnswer,
                'next_correct' => $nextCorrect,
            ])
            ->get()
            ->map(function ($r) {
                $jenis = $r->jenis_baris ?: '-';
                $bantuanTeks = $r->jenis_baris === 'socratic_question_shown'
                    ? $r->socratic_question_text
                    : ($r->jenis_baris === 'socratic_mini_answer' ? $r->socratic_mini_answer : $r->hint_text);

                return [
                    $r->id, (string) $r->created_at, $r->user_id, $r->nama, $r->school, $r->grade, $r->parallel,
                    $r->quiz_session_id, $r->lesson_title, $r->skill, $r->question_id,
                    $jenis, $r->hint_level_shown, $r->sumber ?: '-', $r->socratic_step,
                    $r->prior_answer, $this->yn($r->prior_correct),
                    $bantuanTeks,
                    $r->next_answer, $this->yn($r->next_correct),
                ];
            })->all();

        return [
            'name' => 'Log Bantuan Scaffolding',
            'headers' => [
                'ID Interaksi', 'Waktu', 'ID Siswa', 'Nama Siswa', 'Sekolah', 'Kelas', 'Paralel',
                'ID Sesi Kuis', 'Lesson', 'Skill', 'ID Soal',
                'Jenis Baris', 'Level Bantuan', 'Sumber (rule/llm)', 'Langkah Socratic',
                'Jawaban Sebelum Bantuan', 'Benar Sebelum?',
                'Teks Bantuan / Pertanyaan / Jawaban Mini',
                'Jawaban/Tindakan Sesudah', 'Benar Sesudah?',
            ],
            'rows' => $rows, 'total' => $total, 'truncated' => $total > self::MAX_ROWS,
        ];
    }

    private function sheetAssessmentSubmissions(?array $studentIds, ?Carbon $from, ?Carbon $to): array
    {
        $base = DB::table('assessment_submissions as a')
            ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->leftJoin('lessons as l', 'l.id', '=', 'a.lesson_id')
            ->leftJoin('units as un', 'un.id', '=', 'a.unit_id')
            ->when($studentIds !== null, fn ($q) => $q->whereIn('a.user_id', $studentIds))
            ->when($from, fn ($q) => $q->where('a.created_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('a.created_at', '<=', $to));

        $total = (clone $base)->count();

        $rows = $base->orderBy('a.id')->limit(self::MAX_ROWS)->get([
            'a.id', 'a.created_at', 'a.submitted_at', 'u.name as nama', 'u.school', 'u.grade', 'u.parallel',
            'un.title as unit_title', 'l.title as lesson_title', 'a.type', 'a.skill', 'a.status',
            'a.final_score', 'a.criteria_scores', 'a.feedback',
        ])->map(fn ($r) => [
            $r->id, (string) $r->created_at, (string) ($r->submitted_at ?? ''), $r->nama, $r->school, $r->grade, $r->parallel,
            $r->unit_title, $r->lesson_title, $r->type, $r->skill, $r->status,
            $r->final_score, $r->criteria_scores, $r->feedback,
        ])->all();

        return [
            'name' => 'Submission PrePost',
            'headers' => ['ID', 'Dibuat', 'Dikirim', 'Nama Siswa', 'Sekolah', 'Kelas', 'Paralel', 'Unit', 'Lesson', 'Tipe', 'Skill', 'Status', 'Skor Akhir', 'Skor Rubric (JSON)', 'Feedback'],
            'rows' => $rows, 'total' => $total, 'truncated' => $total > self::MAX_ROWS,
        ];
    }

    private function sheetAssessmentAnswers(?array $studentIds, ?Carbon $from, ?Carbon $to): array
    {
        $base = DB::table('assessment_answers as aa')
            ->join('assessment_submissions as a', 'a.id', '=', 'aa.assessment_submission_id')
            ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->when($studentIds !== null, fn ($q) => $q->whereIn('a.user_id', $studentIds))
            ->when($from, fn ($q) => $q->where('aa.created_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('aa.created_at', '<=', $to));

        $total = (clone $base)->count();

        $rows = $base->orderBy('aa.id')->limit(self::MAX_ROWS)->get([
            'aa.id', 'aa.created_at', 'u.name as nama', 'u.school', 'u.grade', 'u.parallel',
            'a.type', 'a.skill', 'aa.question_type', 'aa.question_id', 'aa.answer', 'aa.selected_option',
            'aa.is_correct', 'aa.score', 'aa.max_score', 'aa.orientation_score', 'aa.complication_score',
            'aa.resolution_score', 'aa.organization_score', 'aa.mechanics_score', 'aa.details_score',
            'aa.fluency_score', 'aa.pronunciation_score', 'aa.vocabulary_score', 'aa.grammar_score', 'aa.feedback',
        ])->map(fn ($r) => [
            $r->id, (string) $r->created_at, $r->nama, $r->school, $r->grade, $r->parallel,
            $r->type, $r->skill, $r->question_type, $r->question_id, $r->answer, $r->selected_option,
            $this->yn($r->is_correct), $r->score, $r->max_score, $r->orientation_score, $r->complication_score,
            $r->resolution_score, $r->organization_score, $r->mechanics_score, $r->details_score,
            $r->fluency_score, $r->pronunciation_score, $r->vocabulary_score, $r->grammar_score, $r->feedback,
        ])->all();

        return [
            'name' => 'Jawaban PrePost Detail',
            'headers' => ['ID', 'Waktu', 'Nama Siswa', 'Sekolah', 'Kelas', 'Paralel', 'Tipe', 'Skill', 'Tipe Soal', 'ID Soal', 'Jawaban', 'Opsi Dipilih', 'Benar?', 'Skor', 'Skor Maks', 'Orientation', 'Complication', 'Resolution', 'Organization', 'Mechanics', 'Details', 'Fluency', 'Pronunciation', 'Vocabulary', 'Grammar', 'Feedback'],
            'rows' => $rows, 'total' => $total, 'truncated' => $total > self::MAX_ROWS,
        ];
    }

    private function sheetWritingPractice(?array $studentIds, ?Carbon $from, ?Carbon $to): array
    {
        $base = DB::table('writing_submissions as w')
            ->leftJoin('users as u', 'u.id', '=', 'w.user_id')
            ->leftJoin('writing_materials as wm', 'wm.id', '=', 'w.writing_material_id')
            ->when($studentIds !== null, fn ($q) => $q->whereIn('w.user_id', $studentIds))
            ->when($from, fn ($q) => $q->where('w.created_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('w.created_at', '<=', $to));

        $total = (clone $base)->count();

        $rows = $base->orderBy('w.id')->limit(self::MAX_ROWS)->get([
            'w.id', 'w.created_at', 'w.submitted_at', 'u.name as nama', 'u.school', 'u.grade', 'u.parallel',
            'wm.title as materi', 'w.answer', 'w.orientation_score', 'w.complication_score',
            'w.resolution_score', 'w.organization_score', 'w.mechanics_score', 'w.final_score', 'w.feedback',
        ])->map(fn ($r) => [
            $r->id, (string) $r->created_at, (string) ($r->submitted_at ?? ''), $r->nama, $r->school, $r->grade, $r->parallel,
            $r->materi, $r->answer, $r->orientation_score, $r->complication_score,
            $r->resolution_score, $r->organization_score, $r->mechanics_score, $r->final_score, $r->feedback,
        ])->all();

        return [
            'name' => 'Latihan Writing',
            'headers' => ['ID', 'Dibuat', 'Dikirim', 'Nama Siswa', 'Sekolah', 'Kelas', 'Paralel', 'Materi', 'Jawaban', 'Orientation', 'Complication', 'Resolution', 'Organization', 'Mechanics', 'Skor Akhir', 'Feedback'],
            'rows' => $rows, 'total' => $total, 'truncated' => $total > self::MAX_ROWS,
        ];
    }

    private function sheetSpeakingPractice(?array $studentIds, ?Carbon $from, ?Carbon $to): array
    {
        $base = DB::table('speaking_submissions as s')
            ->leftJoin('users as u', 'u.id', '=', 's.user_id')
            ->leftJoin('users as p', 'p.id', '=', 's.partner_user_id')
            ->leftJoin('speaking_materials as sm', 'sm.id', '=', 's.speaking_material_id')
            ->when($studentIds !== null, fn ($q) => $q->whereIn('s.user_id', $studentIds))
            ->when($from, fn ($q) => $q->where('s.created_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('s.created_at', '<=', $to));

        $total = (clone $base)->count();

        $rows = $base->orderBy('s.id')->limit(self::MAX_ROWS)->get([
            's.id', 's.created_at', 's.evaluated_at', 'u.name as nama', 'u.school', 'u.grade', 'u.parallel',
            's.submitter_role', 'p.name as partner', 'sm.title as materi', 's.status', 's.audio_duration',
            's.details_score', 's.fluency_score', 's.pronunciation_score', 's.vocabulary_score', 's.grammar_score', 's.total_score', 's.feedback',
        ])->map(fn ($r) => [
            $r->id, (string) $r->created_at, (string) ($r->evaluated_at ?? ''), $r->nama, $r->school, $r->grade, $r->parallel,
            $r->submitter_role, $r->partner, $r->materi, $r->status, $r->audio_duration,
            $r->details_score, $r->fluency_score, $r->pronunciation_score, $r->vocabulary_score, $r->grammar_score, $r->total_score, $r->feedback,
        ])->all();

        return [
            'name' => 'Latihan Speaking',
            'headers' => ['ID', 'Dibuat', 'Dinilai', 'Nama Siswa', 'Sekolah', 'Kelas', 'Paralel', 'Peran', 'Partner', 'Materi', 'Status', 'Durasi Audio (s)', 'Details', 'Fluency', 'Pronunciation', 'Vocabulary', 'Grammar', 'Skor Total', 'Feedback'],
            'rows' => $rows, 'total' => $total, 'truncated' => $total > self::MAX_ROWS,
        ];
    }

    private function sheetLessonProgress(?array $studentIds, ?Carbon $from, ?Carbon $to): array
    {
        $base = DB::table('user_lesson_progress as p')
            ->leftJoin('users as u', 'u.id', '=', 'p.user_id')
            ->leftJoin('lessons as l', 'l.id', '=', 'p.lesson_id')
            ->leftJoin('units as un', 'un.id', '=', 'p.unit_id')
            ->when($studentIds !== null, fn ($q) => $q->whereIn('p.user_id', $studentIds))
            ->when($from, fn ($q) => $q->where('p.created_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('p.created_at', '<=', $to));

        $total = (clone $base)->count();

        $rows = $base->orderBy('p.id')->limit(self::MAX_ROWS)->get([
            'p.id', 'p.created_at', 'p.completed_at', 'u.name as nama', 'u.school', 'u.grade', 'u.parallel',
            'un.title as unit_title', 'l.title as lesson_title', 'p.skill_type', 'p.status', 'p.score',
        ])->map(fn ($r) => [
            $r->id, (string) $r->created_at, (string) ($r->completed_at ?? ''), $r->nama, $r->school, $r->grade, $r->parallel,
            $r->unit_title, $r->lesson_title, $r->skill_type, $r->status, $r->score,
        ])->all();

        return [
            'name' => 'Progress Lesson',
            'headers' => ['ID', 'Dibuat', 'Selesai Pada', 'Nama Siswa', 'Sekolah', 'Kelas', 'Paralel', 'Unit', 'Lesson', 'Jenis Skill', 'Status', 'Skor'],
            'rows' => $rows, 'total' => $total, 'truncated' => $total > self::MAX_ROWS,
        ];
    }

    private function sheetGamification(?array $studentIds, ?Carbon $from, ?Carbon $to): array
    {
        $base = DB::table('gamification_transactions as g')
            ->leftJoin('users as u', 'u.id', '=', 'g.user_id')
            ->when($studentIds !== null, fn ($q) => $q->whereIn('g.user_id', $studentIds))
            ->when($from, fn ($q) => $q->where('g.created_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('g.created_at', '<=', $to));

        $total = (clone $base)->count();

        $rows = $base->orderBy('g.id')->limit(self::MAX_ROWS)->get([
            'g.id', 'g.created_at', 'u.name as nama', 'u.school', 'u.grade', 'u.parallel',
            'g.type', 'g.amount', 'g.reason', 'g.event_key',
        ])->map(fn ($r) => [
            $r->id, (string) $r->created_at, $r->nama, $r->school, $r->grade, $r->parallel,
            $r->type, $r->amount, $r->reason, $r->event_key,
        ])->all();

        return [
            'name' => 'Poin Gamifikasi',
            'headers' => ['ID', 'Waktu', 'Nama Siswa', 'Sekolah', 'Kelas', 'Paralel', 'Tipe (xp/coin)', 'Jumlah', 'Alasan', 'Event Key'],
            'rows' => $rows, 'total' => $total, 'truncated' => $total > self::MAX_ROWS,
        ];
    }

    private function yn(mixed $v): string
    {
        if ($v === null) {
            return '';
        }

        return $v ? 'Ya' : 'Tidak';
    }
}
