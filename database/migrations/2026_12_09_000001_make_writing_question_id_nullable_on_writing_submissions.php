<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| Fix bug: WritingSubmission::create() selama ini mengirim kolom
| "writing_material_id" (tidak ada di tabel ini) padahal kolom asli
| adalah "writing_question_id" (NOT NULL). Akibatnya setiap submit
| Latihan Writing Unit 1-4 gagal dengan SQL error "Unknown column".
|
| WritingMaterial boleh belum punya WritingQuestion (controller sudah
| fallback ke $material->title kalau $question null), jadi kolom ini
| dibuat nullable supaya kasus itu tidak membuat insert gagal lagi.
|--------------------------------------------------------------------------
*/
return new class extends Migration
{
    public function up(): void
    {
        /*
         * Pakai raw SQL (bukan ->change()) karena doctrine/dbal
         * tidak terpasang di project ini. MODIFY mempertahankan
         * foreign key constraint yang sudah ada selama tipe kolom
         * tidak berubah, hanya nullability-nya.
         */
        DB::statement(
            'ALTER TABLE writing_submissions MODIFY writing_question_id BIGINT UNSIGNED NULL'
        );
    }

    public function down(): void
    {
        DB::statement(
            'ALTER TABLE writing_submissions MODIFY writing_question_id BIGINT UNSIGNED NOT NULL'
        );
    }
};
