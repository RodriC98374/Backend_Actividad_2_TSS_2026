<?php

return [
    // v2 agrega 15 preguntas del cuestionario de titulados que faltaban (migración 2026_12_17).
    'dictionary_version' => 'umss-hibrido-v2',
    'legacy_version' => 'umss-encuestas-2026-10-10',
    // Versiones anteriores que siguen leyéndose (importaciones e invitaciones ya creadas).
    'readable_versions' => ['umss-hibrido-v1'],
    'questionnaire_version' => 'academico-titulados-v1',
    'max_schema_fields' => (int) env('SCHEMA_MAX_FIELDS', 1000),
    'max_file_kb' => (int) env('IMPORT_MAX_FILE_KB', 10240),
    'max_pdf_pages' => 64,
    'pdf_python' => env('PDF_PYTHON', '/opt/pdf/bin/python'),
    'max_rows' => (int) env('IMPORT_MAX_ROWS', 10000),
    'max_columns' => (int) env('IMPORT_MAX_COLUMNS', 200),
    'max_sheets' => (int) env('IMPORT_MAX_SHEETS', 20),
    'max_cells' => (int) env('IMPORT_MAX_CELLS', 200000),
    'max_uncompressed_bytes' => (int) env('IMPORT_MAX_UNCOMPRESSED_BYTES', 104857600),
    'token_hours' => (int) env('ADMIN_TOKEN_HOURS', 8),
];
