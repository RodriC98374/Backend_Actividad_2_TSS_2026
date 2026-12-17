<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Recomendación y meta del equipo por indicador ARCUSUR, compartidas por estudio (antes vivían en el navegador). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('indicator_reviews', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('dataset_id')->constrained('datasets')->cascadeOnDelete();
            $t->string('indicator_code', 16);
            $t->text('note')->nullable();
            $t->decimal('target', 5, 2)->nullable();
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestampsTz();
            $t->unique(['dataset_id', 'indicator_code']);
        });
        DB::statement('ALTER TABLE indicator_reviews ADD CONSTRAINT indicator_target_range CHECK (target IS NULL OR (target >= 0 AND target <= 100))');
    }

    public function down(): void
    {
        Schema::dropIfExists('indicator_reviews');
    }
};
