<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('imports', function (Blueprint $t) {
            // Respuestas del archivo asignadas a mano a una opción del catálogo.
            $t->jsonb('value_mappings')->default('[]');
        });
    }

    public function down(): void
    {
        Schema::table('imports', function (Blueprint $t) {
            $t->dropColumn('value_mappings');
        });
    }
};
