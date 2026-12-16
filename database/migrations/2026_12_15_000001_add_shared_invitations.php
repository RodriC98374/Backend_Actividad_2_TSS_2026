<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // max_responses nulo: invitación individual de un solo uso.
        Schema::table('form_invitations', fn (Blueprint $t) => $t->unsignedInteger('max_responses')->nullable());
        Schema::table('direct_submissions', function (Blueprint $t) {
            $t->uuid('submission_key')->nullable();
            $t->dropUnique(['form_invitation_id']);
            $t->unique(['form_invitation_id', 'submission_key']);
        });
        DB::statement('CREATE UNIQUE INDEX direct_submissions_single_use ON direct_submissions (form_invitation_id) WHERE submission_key IS NULL');
    }

    public function down(): void
    {
        // Falla si un enlace compartido ya tiene varias respuestas: no se borran datos.
        DB::statement('DROP INDEX direct_submissions_single_use');
        Schema::table('direct_submissions', function (Blueprint $t) {
            $t->dropUnique(['form_invitation_id', 'submission_key']);
            $t->unique(['form_invitation_id']);
            $t->dropColumn('submission_key');
        });
        Schema::table('form_invitations', fn (Blueprint $t) => $t->dropColumn('max_responses'));
    }
};
