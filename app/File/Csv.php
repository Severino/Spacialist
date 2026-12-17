<?php

namespace App\File;

use App\Exceptions\CsvColumnMismatchException;

class Csv extends Parser {
    private string $delimiter;
    private bool $hasHeaderRow;
    private array $headers = [];
    private int $headerCount = 0;
    private string $encoding = 'UTF-8';
    private int $rows = 0;

    public function __construct(bool $hasHeaderRow = false, string $delimiter = ",", string $encoding = 'UTF-8') {
        $this->hasHeaderRow = $hasHeaderRow;
        $this->delimiter = $delimiter;
        $this->encoding = $encoding;
    }

    public function getHeaders(): array {
        return $this->headers;
    }

    /**
     * Parses a CSV file.
     *
     * Rows are read as CSV records, so a quoted value may contain line
     * breaks. Empty lines are skipped.
     *
     * @param resource $fileHandle - The file handle to the CSV file
     * @param callable $rowCallback - Called with the row (column name => value), its index and the headers
     */
    public function parse($fileHandle, callable $rowCallback): void {
        $rowIndex = 0;
        $this->rows = 0;
        while(($cols = $this->readRecord($fileHandle)) !== false) {
            $this->rows++;
            if($this->hasHeaderRow && $rowIndex === 0) {
                $rowIndex++;
                continue;
            }

            $row = $this->parseRow($cols);
            $rowCallback($row, $rowIndex, $this->headers);
            $rowIndex++;
        }
    }

    /**
     * Gets the headers from the CSV file.
     *
     * If there is no header (hasHeaderRow = false), it will return an array of numbers (1, 2, 3, ...)
     * and the array will not be changed.
     *
     * @param resource $lines - The lines of the CSV file
     * @return array $headers - The headers of the CSV file
     */
    public function parseHeaders($fileHandle): array {
        $cols = $this->readRecord($fileHandle);
        if($cols === false) {
            throw new \Exception("File is empty.");
        }

        if($this->hasHeaderRow) {
            $headers = array_map(fn ($header) => trim($header), $cols);
        } else {
            $headers = [];
            for($i = 1; $i <= count($cols); $i++) {
                $headers[] = "#$i";
            }
        }
        $this->headerCount = count($headers);

        rewind($fileHandle);
        $this->headers = $headers;
        return $headers;
    }

    /**
     * Reads the next record, which may span several lines when a quoted
     * value contains line breaks. Quotes inside a quoted value are doubled
     * (""), as in RFC 4180.
     *
     * @return array|false The values of the record, false at the end of the file
     */
    private function readRecord($fileHandle): array|false {
        $this->skipByteOrderMark($fileHandle);
        while(($cols = fgetcsv($fileHandle, 0, $this->delimiter, '"', '')) !== false) {
            // Skip empty lines
            if(count($cols) === 1 && ($cols[0] === null || trim($cols[0]) === '')) {
                continue;
            }
            return array_map(fn ($value) => $this->normalizeValue($value ?? ''), $cols);
        }
        return false;
    }

    /**
     * Skips the UTF-8 byte order mark at the start of the file (Excel writes
     * one for "CSV UTF-8"), so it doesn't end up in the first column name.
     * Browsers drop it when they read the file, so the column names the
     * client sends don't have it either.
     */
    private function skipByteOrderMark($fileHandle): void {
        if(ftell($fileHandle) !== 0) {
            return;
        }
        if(fread($fileHandle, 3) !== "\xEF\xBB\xBF") {
            rewind($fileHandle);
        }
    }

    /**
     * Converts the value to UTF-8 and turns vertical tabs into line breaks.
     * Some programs (e.g. FileMaker) export a line break inside a value
     * as vertical tab, to keep each record on one line.
     */
    private function normalizeValue(string $value): string {
        return str_replace("\v", "\n", $this->toUtf8($value));
    }

    /**
     * Maps the values of a record to the headers.
     *
     * @param array $cols - The values of the record
     * @return array $row - Associative array using the headers as keys and the values from the line as values
     */
    private function parseRow(array $cols): array {
        if(empty($this->headers)) {
            throw new \Exception("Headers are not set. Run parseHeaders first.");
        }

        $row = [];
        $colCount = count($cols);
        if($this->headerCount != $colCount) {
            $headerRow = implode($this->delimiter, $this->headers);
            $dataRow = implode($this->delimiter, $cols);
            throw new CsvColumnMismatchException($headerRow, $dataRow, $this->headerCount, $colCount);
        }
        for($i = 0; $i < $colCount; $i++) {
            $row[$this->headers[$i]] = trim($cols[$i]);
        }
        return $row;
    }

    /**
     * Converts the data to UTF-8 if it is not already.
     *
     * @param array|string $data - The data to convert
     * @return array|string $data - The converted data
     */
    private function toUtf8(array|string $data): array|string {
        if($this->isUtf8()) return $data;

        $tgt = 'UTF-8';
        if(is_array($data)) {
            $data = array_map(fn ($str) => iconv($this->encoding, $tgt, $str), $data);
        } else {
            $data = iconv($this->encoding, $tgt, $data);
        }

        return $data;
    }

    private function isUtf8(): bool {
        return $this->encoding == 'UTF-8';
    }

    public function getRows(): int {
        return $this->rows;
    }

    public function getDataRows(): int {
        return $this->rows - ($this->hasHeaderRow ? 1 : 0);
    }

    private function verifyColumnExists(string $column): void {
        if(!in_array($column, $this->headers)) {
            throw new \Exception("Column '$column' does not exist.");
        }
    }
}
