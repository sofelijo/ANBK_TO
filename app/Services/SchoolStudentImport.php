<?php

namespace App\Services;

use App\Models\School;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Xls;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use Throwable;

class SchoolStudentImport
{
    public function __construct(private SchoolStudentProvisioner $provisioner) {}

    public function import(UploadedFile $file, School $school, User $operator): array
    {
        try {
            $reader = IOFactory::createReaderForFile($file->getRealPath());
            if (! $reader instanceof Xlsx && ! $reader instanceof Xls) {
                throw new \RuntimeException('Unsupported workbook');
            }
            $info = collect($reader->listWorksheetInfo($file->getRealPath()));
            $sheetInfo = $info->firstWhere('worksheetName', 'Siswa') ?? $info->first();
            if (! $sheetInfo || $sheetInfo['totalRows'] > 1010 || $sheetInfo['totalColumns'] > 30) {
                throw ValidationException::withMessages(['file' => 'File terlalu besar. Maksimal 1.000 siswa per unggahan; hapus baris atau kolom tambahan.']);
            }
            $reader->setLoadSheetsOnly($sheetInfo['worksheetName']);
            $reader->setReadEmptyCells(false);
            $workbook = $reader->load($file->getRealPath());
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw ValidationException::withMessages(['file' => 'File Excel tidak dapat dibaca. Gunakan template .xlsx atau .xls yang disediakan.']);
        }

        try {
            $sheet = $workbook->getSheet(0);
            $columns = [];
            $headerRow = null;
            for ($row = 1; $row <= min(10, $sheet->getHighestDataRow()); $row++) {
                $headers = [];
                for ($column = 1; $column <= min(30, $sheetInfo['totalColumns']); $column++) {
                    $cell = $sheet->getCell([$column, $row]);
                    if ($cell->getDataType() !== DataType::TYPE_FORMULA) {
                        $headers[strtolower(trim((string) $cell->getValue()))] = $column;
                    }
                }
                if (isset($headers['nama'], $headers['nisn'], $headers['password'])) {
                    $columns = $headers;
                    $headerRow = $row;
                    break;
                }
            }
            if ($headerRow === null) {
                throw ValidationException::withMessages(['file' => 'Header tidak sesuai template. Kolom nisn, nama, dan password wajib tersedia.']);
            }
            if ($sheet->getHighestDataRow() - $headerRow > 1000) {
                throw ValidationException::withMessages(['file' => 'Maksimal 1.000 baris data per unggahan. Hapus baris tambahan.']);
            }

            $result = ['imported' => 0, 'errors' => []];
            $count = 0;
            for ($row = $headerRow + 1; $row <= $sheet->getHighestDataRow(); $row++) {
                $values = [];
                $formula = false;
                foreach (['nama', 'nisn', 'password'] as $name) {
                    $cell = isset($columns[$name]) ? $sheet->getCell([$columns[$name], $row]) : null;
                    $formula = $formula || $cell?->getDataType() === DataType::TYPE_FORMULA;
                    $values[$name] = $cell === null || $cell->getDataType() === DataType::TYPE_FORMULA
                        ? '' : ($name === 'password' ? $cell->getFormattedValue() : trim($name === 'nisn' ? $cell->getFormattedValue() : (string) $cell->getValue()));
                }
                if (! $formula && implode('', $values) === '') {
                    continue;
                }
                if (++$count > 1000) {
                    throw ValidationException::withMessages(['file' => 'Maksimal 1.000 siswa per unggahan.']);
                }
                try {
                    if ($formula) {
                        throw ValidationException::withMessages(['file' => 'Gunakan nilai langsung, bukan rumus Excel.']);
                    }
                    $this->provisioner->create($school, $operator, [
                        'name' => $values['nama'], 'nisn' => $values['nisn'],
                        'password' => $values['password'],
                    ]);
                    $result['imported']++;
                } catch (ValidationException $exception) {
                    $result['errors'][] = ['row' => $row, 'message' => collect($exception->errors())->flatten()->implode(' ')];
                }
            }
            if ($count === 0) {
                throw ValidationException::withMessages(['file' => 'Belum ada data siswa. Isi template mulai dari baris di bawah header.']);
            }

            return $result;
        } finally {
            $workbook->disconnectWorksheets();
        }
    }
}
