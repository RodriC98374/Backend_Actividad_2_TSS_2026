<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Unidad elegida al importar para los números sin unidad (T13, tiempo sin empleo): meses o años,
 * una sola vez por hoja. Las respuestas que ya dicen la unidad no dependen de esta elección.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('import_sheets', fn (Blueprint $t) => $t->jsonb('unit_rules')->nullable());
    }

    public function down(): void
    {
        Schema::table('import_sheets', fn (Blueprint $t) => $t->dropColumn('unit_rules'));
    }
};
