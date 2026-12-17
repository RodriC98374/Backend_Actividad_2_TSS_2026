<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Catálogo umss-hibrido-v2: el de v1 más 15 preguntas del cuestionario de titulados que faltaban
 * (empresa, rubro, sector, departamento, área, cargo, pertinencia, antigüedad, medio, remuneración,
 * razón de no trabajar en el área y si trabajó antes). Las versiones publicadas no se modifican:
 * v2 es una versión nueva de cada encuesta; empleadores queda igual que en v1.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Entrada congelada: un cambio futuro va en otra versión, no en este archivo.
        $data = json_decode(file_get_contents(database_path('data/survey-catalog-2026-12-17-titulados-v2.json')), true, flags: JSON_THROW_ON_ERROR);
        foreach (['titulados', 'empleadores'] as $survey) {
            $schema = DB::table('survey_schemas')->where('legacy_survey_type', $survey)->first();
            $previous = DB::table('survey_schema_versions')->where('schema_id', $schema->id)->where('legacy_dictionary_version', $data['based_on'])->where('status', 'published')->first();
            if (! $previous || DB::table('survey_schema_versions')->where('schema_id', $schema->id)->where('legacy_dictionary_version', $data['dictionary_version'])->exists()) {
                continue;
            }
            $fields = [];
            foreach (DB::table('survey_field_definitions')->where('schema_version_id', $previous->id)->orderBy('legacy_position')->pluck('legacy_payload') as $payload) {
                $field = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
                $fields[] = $field;
                foreach ($data['insert'] as $block) {
                    if ($survey === 'titulados' && $field['id'] === $block['after']) {
                        array_push($fields, ...$block['fields']);
                    }
                }
            }
            $fieldIds = DB::table('survey_fields')->where('schema_id', $schema->id)->pluck('id', 'code')->all();
            foreach ($fields as $field) {
                if (! isset($fieldIds[$field['id']])) {
                    $fieldIds[$field['id']] = (string) Str::uuid();
                    DB::table('survey_fields')->insert(['id' => $fieldIds[$field['id']], 'schema_id' => $schema->id, 'code' => $field['id']]);
                }
            }
            // Se crea como borrador (las publicadas no admiten cambios) y se publica al final.
            $versionId = (string) Str::uuid();
            $number = DB::table('survey_schema_versions')->where('schema_id', $schema->id)->max('version_number') + 1;
            DB::table('survey_schema_versions')->insert(['id' => $versionId, 'schema_id' => $schema->id, 'version_number' => $number, 'revision' => 1, 'status' => 'draft', 'legacy_dictionary_version' => $data['dictionary_version'], 'created_at' => now(), 'updated_at' => now()]);
            foreach ($fields as $position => $field) {
                $definitionId = (string) Str::uuid();
                DB::table('survey_field_definitions')->insert(['id' => $definitionId, 'schema_id' => $schema->id, 'schema_version_id' => $versionId, 'field_id' => $fieldIds[$field['id']], 'label' => $field['label'], 'type' => $field['type'], 'sensitive' => $field['type'] === 'contact', 'legacy_payload' => json_encode($field, JSON_THROW_ON_ERROR), 'legacy_position' => $position]);
                foreach ($field['options'] as $optionPosition => $option) {
                    DB::table('survey_field_options')->insert(['definition_id' => $definitionId, 'schema_version_id' => $versionId, 'code' => $option['code'], 'label' => $option['label'], 'position' => $optionPosition]);
                }
            }
            DB::table('survey_schema_versions')->where('id', $versionId)->update(['status' => 'published', 'content_hash' => hash('sha256', json_encode($fields, JSON_THROW_ON_ERROR)), 'published_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // Las versiones publicadas son inmutables por diseño; para volver atrás basta con apuntar
        // config('surveys.dictionary_version') a umss-hibrido-v1.
    }
};
