<?php

namespace App\Gnucash\Import;

use App\Gnucash\Write\WriteRejected;

/**
 * Turns the bytes of a delimited text file into rows of cells. Handles a byte-order mark, UTF-16, Windows-1252,
 * quoted values (including doubled quotes and line breaks inside quotes), and any of CR, LF or CRLF line ends.
 * Cells are trimmed. Every record keeps its original line number; blank lines come back as records with empty cells.
 */
final class CsvReader
{
    public const MAX_RECORDS = 20000;

    public const MAX_COLUMNS = 200;

    public const DELIMITERS = [',', ';', "\t", '|'];

    /**
     * @param  ?string  $encoding a declared encoding (e.g. from a GnuCash preset); UTF-8 means "detect"
     * @return array{text: string, encoding: string}
     */
    public static function decode(string $bytes, ?string $encoding = null): array
    {
        if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
            return ['text' => substr($bytes, 3), 'encoding' => 'UTF-8'];
        }
        foreach (["\xFF\xFE" => 'UTF-16LE', "\xFE\xFF" => 'UTF-16BE'] as $bom => $enc) {
            if (str_starts_with($bytes, $bom)) {
                return ['text' => (string) mb_convert_encoding(substr($bytes, 2), 'UTF-8', $enc), 'encoding' => $enc];
            }
        }
        if (str_contains($bytes, "\0")) {
            throw WriteRejected::because('That does not look like a text file (it contains binary data).', 'file');
        }
        $declared = $encoding !== null ? strtoupper(trim($encoding)) : '';
        if ($declared !== '' && ! in_array($declared, ['UTF-8', 'UTF8', 'AUTO'], true)
            && in_array($declared, array_map('strtoupper', mb_list_encodings()), true)) {
            return ['text' => (string) mb_convert_encoding($bytes, 'UTF-8', $declared), 'encoding' => $declared];
        }
        if (mb_check_encoding($bytes, 'UTF-8')) {
            return ['text' => $bytes, 'encoding' => 'UTF-8'];
        }

        return ['text' => (string) mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252'), 'encoding' => 'Windows-1252'];
    }

    /**
     * @return array{records: list<array{line:int, cells:list<string>}>, delimiter: string, encoding: string}
     */
    public static function read(string $bytes, ?string $preferredDelimiter = null, ?string $encoding = null): array
    {
        ['text' => $text, 'encoding' => $used] = self::decode($bytes, $encoding);
        $text = strtr($text, ["\r\n" => "\n", "\r" => "\n"]);

        $delimiter = null;
        if ($preferredDelimiter !== null && in_array($preferredDelimiter, self::DELIMITERS, true)) {
            // A preset's separator is only a hint: if it does not split the file, detect instead.
            $widest = 0;
            foreach (array_slice(self::nonBlank(self::parse($text, $preferredDelimiter, true)), 0, 40) as $r) {
                $widest = max($widest, count($r['cells']));
            }
            $delimiter = $widest >= 2 ? $preferredDelimiter : null;
        }
        $delimiter ??= self::detectDelimiter($text);

        $records = self::parse($text, $delimiter);
        if (count($records) > self::MAX_RECORDS) {
            throw WriteRejected::because('That file has more than '.number_format(self::MAX_RECORDS).' lines. Split it and import the parts.', 'file');
        }

        return ['records' => $records, 'delimiter' => $delimiter, 'encoding' => $used];
    }

    /** @param list<array{line:int, cells:list<string>}> $records @return list<array{line:int, cells:list<string>}> */
    public static function nonBlank(array $records): array
    {
        return array_values(array_filter($records, fn ($r) => array_filter($r['cells'], fn ($c) => $c !== '') !== []));
    }

    /** The delimiter that splits the first lines into the most consistent number of columns (comma if none does). */
    public static function detectDelimiter(string $text): string
    {
        $sample = substr($text, 0, 65536);
        $best = ',';
        $bestScore = 0.0;
        foreach (self::DELIMITERS as $d) {
            $counts = [];
            foreach (array_slice(self::nonBlank(self::parse($sample, $d, true)), 0, 40) as $r) {
                $counts[] = count($r['cells']);
            }
            if ($counts === []) {
                continue;
            }
            $freq = array_count_values($counts);
            arsort($freq);
            $modal = (int) array_key_first($freq);
            $score = $modal >= 2 ? $modal * ($freq[$modal] / count($counts)) : 0.0;
            if ($score > $bestScore) {
                [$best, $bestScore] = [$d, $score];
            }
        }

        return $best;
    }

    /**
     * @param  bool  $lenient  stop quietly at an unterminated quote (used on samples cut mid-line)
     * @return list<array{line:int, cells:list<string>}>
     */
    public static function parse(string $text, string $delimiter, bool $lenient = false): array
    {
        $records = [];
        $cells = [];
        $cell = '';
        $inQuotes = false;
        $atCellStart = true;
        $line = 1;
        $recordLine = 1;
        $quoteLine = 1;
        $len = strlen($text);

        $endCell = function () use (&$cells, &$cell, &$atCellStart): void {
            $cells[] = trim($cell);
            $cell = '';
            $atCellStart = true;
        };
        $endRecord = function () use (&$records, &$cells, &$recordLine, &$line, $delimiter): void {
            if (count($cells) > self::MAX_COLUMNS) {
                throw WriteRejected::because('Line '.$recordLine.' has more than '.self::MAX_COLUMNS.' columns. Is the separator right?', 'file');
            }
            // Blank lines are kept (as empty records): GnuCash counts them in "lines to skip", so a saved setting
            // that skips 7 lines means seven records here too. The row parser ignores empty records.
            $records[] = ['line' => $recordLine, 'cells' => $cells];
            $cells = [];
            $recordLine = $line + 1;
        };

        for ($i = 0; $i < $len; $i++) {
            $c = $text[$i];
            if ($inQuotes) {
                if ($c === '"') {
                    if (($text[$i + 1] ?? '') === '"') {
                        $cell .= '"';
                        $i++;
                    } else {
                        $inQuotes = false;
                    }
                } else {
                    if ($c === "\n") {
                        $line++;
                    }
                    $cell .= $c;
                }

                continue;
            }
            if ($c === '"' && $atCellStart) {
                $inQuotes = true;
                $quoteLine = $line;
                $atCellStart = false;
            } elseif ($c === $delimiter) {
                $endCell();
            } elseif ($c === "\n") {
                $endCell();
                $endRecord();
                $line++;
                $recordLine = $line;
            } else {
                $cell .= $c;
                if ($c !== ' ' && $c !== "\t") {
                    $atCellStart = false;
                }
            }
        }
        if ($inQuotes && ! $lenient) {
            throw WriteRejected::because("The file ends inside a quoted value (the quote opened on line {$quoteLine} is never closed).", 'file');
        }
        if ($cell !== '' || $cells !== []) {
            $endCell();
            $endRecord();
        }

        return $records;
    }
}
