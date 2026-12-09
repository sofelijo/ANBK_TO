<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MonitoringExcelExport
{
    public function download(array $monitor, array $school): StreamedResponse
    {
        $filename = "toa-monitoring-{$school['npsn']}-{$monitor['assessment']['id']}.xlsx";

        return response()->streamDownload(function () use ($monitor, $school): void {
            $book = new Spreadsheet;
            try {
                $sheet = $book->getActiveSheet();
                $sheet->setTitle('Monitoring TOA');
                $rows = [
                    ['TOA — Monitoring Try Out Adaptif'],
                    ['Sekolah', $school['name']],
                    ['NPSN', (string) $school['npsn']],
                    ['Paket', $monitor['assessment']['title']],
                    ['Diperbarui', $this->formatTime($monitor['refreshed_at'])],
                    ['Keterangan', 'Nomor soal mengikuti urutan masing-masing peserta. Nilai dan status benar/salah mengikuti akses monitoring.'],
                    [],
                    array_merge(
                        ['Nama Siswa', 'NISN', 'Kelas', 'Status', 'Mulai', 'Dikumpulkan', 'Soal Terjawab', 'Jumlah Soal', 'Benar', 'Salah', 'Nilai', 'Nilai Maksimal', 'Capaian (%)'],
                        array_map(fn (int $position): string => "Soal {$position}", $monitor['question_count'] > 0 ? range(1, $monitor['question_count']) : []),
                    ),
                ];
                $statuses = ['in_progress' => 'Sedang mengerjakan', 'processing' => 'Menunggu nilai', 'submitted' => 'Selesai'];
                $cellStatuses = ['correct' => 'Benar', 'incorrect' => 'Salah', 'answered' => 'Terjawab', 'unanswered' => 'Belum dijawab'];
                foreach ($monitor['rows'] as $row) {
                    $cells = array_fill(0, $monitor['question_count'], 'Tidak ada soal');
                    foreach ($row['cells'] as $cell) {
                        $cells[$cell['position'] - 1] = $cellStatuses[$cell['status']];
                    }
                    $rows[] = array_merge([
                        $row['student']['name'], (string) ($row['student']['nisn'] ?? ''), $row['student']['grade_level'],
                        $statuses[$row['status']], $this->formatTime($row['started_at']), $this->formatTime($row['submitted_at']),
                        $row['answered_count'], $monitor['question_count'], $row['correct_count'], $row['incorrect_count'],
                        $row['score'], $row['max_score'], $row['achievement_percentage'],
                    ], $cells);
                }
                foreach ($rows as $rowIndex => $values) {
                    foreach ($values as $columnIndex => $value) {
                        $sheet->setCellValueExplicit(
                            [$columnIndex + 1, $rowIndex + 1],
                            $value,
                            $value === null ? DataType::TYPE_NULL : (is_int($value) || is_float($value) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING),
                        );
                    }
                }
                $lastColumn = Coordinate::stringFromColumnIndex(13 + $monitor['question_count']);
                $sheet->getStyle("A8:{$lastColumn}8")->getFont()->setBold(true);
                $sheet->setAutoFilter("A8:{$lastColumn}".$sheet->getHighestRow());
                $sheet->freezePane('C9');
                $sheet->getDefaultColumnDimension()->setWidth(18);
                $sheet->getColumnDimension('A')->setWidth(32);
                $sheet->getColumnDimension('B')->setWidth(22);
                (new Xlsx($book))->save('php://output');
            } finally {
                $book->disconnectWorksheets();
            }
        }, $filename, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    private function formatTime(mixed $value): string
    {
        return $value ? CarbonImmutable::parse($value)->setTimezone(config('app.timezone'))->format('d/m/Y H:i:s') : '';
    }
}
