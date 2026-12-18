<?php

namespace App\Http\Controllers;

use App\Domain\Catalog\Catalog;
use App\Domain\Surveys\Analytics;
use App\Domain\Surveys\Normalizer;
use App\Models\DataExport;
use App\Models\Dataset;
use App\Support\Api;
use App\Support\ApiProblem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class ExportController extends Controller
{
    private const SURVEYS = ['titulados' => 'Titulados', 'empleadores' => 'Empleadores'];

    public function store(Request $r, Dataset $dataset, Analytics $analytics, Catalog $catalog)
    {
        $v = $r->validate(['expected_data_version' => 'required|integer|min:0', 'format' => 'required|in:csv,xlsx', 'kind' => 'required|in:distribution,numeric-summary,crosstab', 'survey_type' => 'required|in:titulados,empleadores', 'field_id' => 'required|string', 'column_field_id' => 'required_if:kind,crosstab|string', 'filters' => 'sometimes|array']);
        [$export,$result] = DB::transaction(function () use ($r, $dataset, $analytics, $v) {
            $d = Dataset::sharedLock()->findOrFail($dataset->id);
            Api::revision($d->data_version, $v['expected_data_version']);
            $result = $analytics->calculate($d, $v, $v['kind']);
            $export = DataExport::create(['dataset_id' => $d->id, 'requested_by' => $r->user()->id, 'data_version' => $d->data_version, 'rules_version' => Normalizer::VERSION, 'specification' => $v, 'status' => 'processing', 'expires_at' => now()->addDays(7)]);

            return [$export, $result];
        });
        try {
            $table = $this->table($result, $v, $catalog);
            $path = 'exports/'.$export->id.'.'.$v['format'];
            Storage::disk('local')->makeDirectory('exports');
            $absolute = Storage::disk('local')->path($path);
            if ($v['format'] === 'csv') {
                // Igual que «Descargar todas las preguntas»: punto y coma y coma decimal, como lo abre Excel en español.
                $handle = fopen($absolute, 'wb');
                fwrite($handle, "\xEF\xBB\xBF");
                foreach ($table as $row) {
                    fputcsv($handle, array_map(fn ($c) => is_float($c) ? str_replace('.', ',', (string) $c) : self::safeCsv($c), $row), ';', '"', '');
                }fclose($handle);
            } else {
                $book = new Spreadsheet;
                $this->writeSheet($book->getActiveSheet()->setTitle('Resultado'), $table);
                $this->writeSheet($book->createSheet()->setTitle('Información'), [['Dato', 'Valor'], ...$this->information($dataset, $result, $v)]);
                $book->setActiveSheetIndex(0);
                (new Xlsx($book))->save($absolute);
                $book->disconnectWorksheets();
            }
            $export->update(['status' => 'ready', 'storage_path' => $path]);
        } catch (\Throwable $e) {
            $export->update(['status' => 'failed', 'failure_code' => 'export_failed']);
            report($e);
            throw new ApiProblem('export_failed', 'No se pudo generar el archivo.', 500);
        }

        return Api::data($export->fresh(), 201);
    }

    /** Filas del archivo con encabezados legibles: lo que se ve en pantalla, sin códigos internos. */
    private function table(array $result, array $v, Catalog $catalog): array
    {
        $survey = self::SURVEYS[$v['survey_type']];
        $question = $catalog->field($v['survey_type'], $v['field_id'])['label'];
        $pct = fn ($p) => $p === null ? '' : (float) $p;
        if ($v['kind'] === 'crosstab') {
            $columnQuestion = $catalog->field($v['survey_type'], $v['column_field_id'])['label'];
            $rowLabels = array_column($result['rows'], 'label', 'code');
            $columnLabels = array_column($result['columns'], 'label', 'code');
            $rows = [['Encuesta', 'Pregunta en filas', 'Respuesta en filas', 'Pregunta en columnas', 'Respuesta en columnas', 'Personas', 'Porcentaje', 'Personas con ambas respuestas']];
            foreach ($result['cells'] as $c) {
                $rows[] = [$survey, $question, $rowLabels[$c['row_code']] ?? $c['row_code'], $columnQuestion, $columnLabels[$c['column_code']] ?? $c['column_code'], $c['count'], $pct($c['percentage']), $result['denominator']];
            }

            return $rows;
        }
        if ($v['kind'] === 'numeric-summary') {
            $num = fn ($x) => $x === null ? '' : (float) $x;

            return [
                ['Encuesta', 'Pregunta', 'Respuestas válidas', 'Promedio', 'Mínimo', 'Máximo', 'Desviación estándar', 'Total de participantes'],
                [$survey, $question, $result['count'], $num($result['mean']), $num($result['min']), $num($result['max']), $num($result['sample_standard_deviation']), $result['total_responses']],
            ];
        }
        $rows = [['Encuesta', 'Pregunta', 'Respuesta', 'Personas', 'Porcentaje', 'Respuestas válidas', 'Total de participantes']];
        foreach ($result['items'] as $item) {
            $rows[] = [$survey, $question, $item['label'], $item['count'], $pct($item['percentage']), $result['denominator'], $result['total_responses']];
        }

        return $rows;
    }

    /** Datos para rastrear el archivo: van en una hoja aparte para que el resultado quede limpio. */
    private function information(Dataset $dataset, array $result, array $v): array
    {
        $notes = ($result['multiple_selection'] ?? false) ? [['Nota', 'Varias respuestas por persona: los porcentajes no suman 100.']] : [];

        return [
            ['Estudio', $dataset->name],
            ['Encuesta', self::SURVEYS[$v['survey_type']]],
            ['Código de la pregunta', $v['field_id'].(isset($v['column_field_id']) ? ' × '.$v['column_field_id'] : '')],
            ['Base de los porcentajes', $v['kind'] === 'crosstab' ? 'Personas con ambas respuestas válidas' : 'Personas con respuesta válida'],
            ['Filtros aplicados', $result['filters'] ? json_encode($result['filters'], JSON_UNESCAPED_UNICODE) : 'Ninguno'],
            ['Generado', now()->timezone('America/La_Paz')->format('d/m/Y H:i')],
            ['Identificador del estudio', $dataset->id],
            ['Versión de los datos', $result['data_version']],
            ['Versión de las reglas', Normalizer::VERSION],
            ...$notes,
        ];
    }

    private function writeSheet(Worksheet $sheet, array $rows): void
    {
        foreach ($rows as $ri => $row) {
            foreach ($row as $ci => $value) {
                $sheet->setCellValueExplicit([$ci + 1, $ri + 1], $value ?? '', is_int($value) || is_float($value) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
                if (is_float($value)) {
                    // Se guarda el valor exacto; solo se muestra con dos decimales.
                    $sheet->getStyle([$ci + 1, $ri + 1])->getNumberFormat()->setFormatCode('0.00');
                }
            }
        }
        $last = Coordinate::stringFromColumnIndex(count($rows[0]));
        $sheet->getStyle("A1:{$last}1")->getFont()->setBold(true);
        $sheet->freezePane('A2');
        foreach (range(1, count($rows[0])) as $ci) {
            $longest = max(array_map(fn ($r) => mb_strlen((string) ($r[$ci - 1] ?? '')), $rows));
            $sheet->getColumnDimensionByColumn($ci)->setWidth(min(60, max(10, $longest + 2)));
        }
        $sheet->getStyle("A1:{$last}".count($rows))->getAlignment()->setWrapText(true)->setVertical('top');
    }

    public static function safeCsv(mixed $v): mixed
    {
        return is_string($v) && preg_match('/^[\s]*[=+\-@]/u', $v) ? "'".$v : $v;
    }

    private function access(Request $r, DataExport $export): void
    {
        if ($export->requested_by !== $r->user()->id) {
            throw new ApiProblem('forbidden', 'La exportación pertenece a otro administrador.', 403);
        }
    }

    public function show(Request $r, DataExport $export)
    {
        $this->access($r, $export);

        return Api::data($export);
    }

    public function download(Request $r, DataExport $export)
    {
        $this->access($r, $export);
        if ($export->status !== 'ready' || $export->expires_at->isPast()) {
            throw new ApiProblem('export_unavailable', 'Exportación no disponible o vencida.', 409);
        }

        return Storage::disk('local')->download($export->storage_path, 'encuestas-'.$export->id.'.'.$export->specification['format']);
    }
}
