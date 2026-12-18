<?php

namespace App\Models;

class SurveyImport extends UuidEntity
{
    protected $table = 'imports';

    public $timestamps = true;

    protected $hidden = ['storage_path', 'storage_disk', 'value_mappings'];

    protected $appends = ['replaced_by_import_id'];

    protected function casts(): array
    {
        return ['counts' => 'array', 'configuration_revision' => 'integer', 'committed_at' => 'datetime', 'value_mappings' => 'array'];
    }

    /** Carga que reemplazó a esta: sus respuestas dejaron de contar, aunque sigue «incorporada» en el historial. */
    public function getReplacedByImportIdAttribute(): ?string
    {
        if ($this->status !== 'committed') {
            return null;
        }

        return ImportCommitRequest::where('response_status', 200)->where('request_body->policy->replace_import_id', $this->id)->value('import_id');
    }
}
