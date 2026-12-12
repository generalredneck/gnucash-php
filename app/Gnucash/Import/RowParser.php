<?php

namespace App\Gnucash\Import;

use App\Gnucash\Services\AccountNode;
use App\Gnucash\Write\HeaderInput;
use App\Gnucash\Write\WriteRejected;

/**
 * Applies an ImportMapping to the records of a file and returns one candidate row per data line.
 * Row status: new (can be imported), skipped (nothing to import, with a reason), error (the line cannot be read).
 */
final class RowParser
{
    /**
     * @param  list<array{line:int, cells:list<string>}>  $records every record in the file, header lines included
     * @param  array<string,AccountNode>  $nodes
     * @return array{rows: list<array<string,mixed>>, dateFormat: ?string, notes: list<string>}
     */
    public function parse(array $records, ImportMapping $m, int $scale, array $nodes, string $accountGuid, int $maxRows): array
    {
        $data = array_slice($records, $m->skipTop, max(0, count($records) - $m->skipTop - $m->skipBottom));
        if ($m->skipAlt) {
            $data = array_values(array_filter($data, fn ($_, $k) => $k % 2 === 0, ARRAY_FILTER_USE_BOTH));
        }
        if (count($data) > $maxRows) {
            throw WriteRejected::because(sprintf('That file has %s data lines after the skipped ones; the limit is %s per import. Split the file and import the parts.', number_format(count($data)), number_format($maxRows)), 'file');
        }

        $cols = fn (string ...$r) => $m->columns(...$r);
        [$dateC, $descC, $memoC, $numC, $notesC, $catC, $idC, $balC] = [$cols('date'), $cols('description'), $cols('memo'), $cols('num'), $cols('notes'), $cols('category'), $cols('id'), $cols('balance')];
        $plus = array_merge($cols('amount'), $cols('deposit'));
        $minus = array_merge($cols('amount_neg'), $cols('withdrawal'));
        $notes = [];

        // Date format: the preset's, or whichever one reads every date in the file.
        $format = $m->dateFormat;
        if ($format === 'auto') {
            $samples = [];
            foreach (array_slice($data, 0, 200) as $r) {
                foreach ($dateC as $c) {
                    if (($r['cells'][$c] ?? '') !== '') {
                        $samples[] = $r['cells'][$c];
                        break;
                    }
                }
            }
            $candidates = DateParser::candidates($samples);
            $format = $candidates[0] ?? 'ymd';
            if (count($candidates) > 1) {
                $notes[] = 'The dates could be read more than one way (for example 01/02/2026). They were read as '.DateParser::FORMATS[$format][0].'; if that is wrong, change "Date format".';
            } elseif ($candidates === [] && $samples !== []) {
                $notes[] = 'No single date format reads every date in the file; rows with a date that does not fit are marked.';
            }
        }

        $byName = $byLeaf = [];
        foreach ($nodes as $n) {
            if (! $n->placeholder && $n->guid !== $accountGuid) {
                $byName[mb_strtolower($n->fullname)] = $n->fullname;
                $byLeaf[mb_strtolower($n->name)][] = $n->fullname;
            }
        }

        $rows = [];
        $seen = [];
        foreach ($data as $i => $rec) {
            $cell = fn (int $c) => trim((string) ($rec['cells'][$c] ?? ''));
            $join = fn (array $cs) => trim((string) preg_replace('/\s+/u', ' ', implode(' ', array_filter(array_map($cell, $cs), fn ($v) => $v !== ''))));
            $first = function (array $cs) use ($cell) {
                foreach ($cs as $c) {
                    if ($cell($c) !== '') {
                        return $cell($c);
                    }
                }

                return '';
            };

            $dateRaw = $first($dateC);
            $desc = $join($descC);
            $row = [
                'i' => $i, 'line' => $rec['line'], 'status' => 'new', 'action' => 'add', 'date' => '', 'dateRaw' => $dateRaw,
                'payee' => $desc, 'memo' => $join($memoC), 'num' => $first($numC), 'notes' => $join($notesC), 'amount' => null,
                'balance' => $first($balC), 'category' => '', 'suggestion' => null, 'match' => null,
                'errors' => [], 'warnings' => [], 'reason' => '', 'id' => '', 'idRaw' => $first($idC),
            ];

            $hasAmount = false;
            $total = 0;
            $amountErrors = [];
            foreach ([[$plus, 1], [$minus, -1]] as [$set, $sign]) {
                foreach ($set as $c) {
                    if ($cell($c) === '') {
                        continue;
                    }
                    $hasAmount = true;
                    [$norm, $err] = AmountParser::parse($cell($c), $m->decimal);
                    if ($err !== null) {
                        $amountErrors[] = $err;
                    } elseif ($norm !== null) {
                        [$minor, $err2] = AmountParser::toMinor($norm, $scale);
                        $err2 !== null ? $amountErrors[] = $err2 : $total += $sign * $minor;
                    }
                }
            }

            if ($dateRaw === '' && ! $hasAmount) {
                if ($desc === '') {
                    continue;                                   // nothing in the line that matters
                }
                $row['status'] = 'skipped';
                $row['action'] = 'skip';
                $row['reason'] = 'No date or amount (a heading or summary line?)';
                $rows[] = $row;

                continue;
            }

            $date = null;
            if ($dateRaw === '') {
                $row['errors'][] = 'There is no date.';
            } elseif (($date = DateParser::parse($dateRaw, $format)) === null) {
                $row['errors'][] = "\"{$dateRaw}\" is not a valid ".DateParser::FORMATS[$format][0].' date.';
            }
            $row['date'] = $date ?? '';
            array_push($row['errors'], ...$amountErrors);

            if ($row['errors'] !== []) {
                $row['status'] = 'error';
                $row['action'] = 'skip';
            } elseif (! $hasAmount) {
                $row['status'] = 'skipped';
                $row['action'] = 'skip';
                $row['reason'] = 'No amount (an opening-balance or heading line?)';
            } elseif ($total === 0) {
                $row['status'] = 'skipped';
                $row['action'] = 'skip';
                $row['reason'] = 'The amount is zero';
            } else {
                $row['amount'] = $total;
            }

            // The other account, when the file names one.
            $catRaw = $first($catC);
            if ($catRaw !== '' && $row['status'] === 'new') {
                $k = mb_strtolower($catRaw);
                if (isset($byName[$k])) {
                    $row['category'] = $byName[$k];
                } elseif (count($byLeaf[$k] ?? []) === 1) {
                    $row['category'] = $byLeaf[$k][0];
                } else {
                    $row['warnings'][] = 'The file names the account "'.$catRaw.'", which is not an account in this book'.(count($byLeaf[$k] ?? []) > 1 ? ' by that exact name (several share the last part)' : '').'.';
                }
            }

            if ($row['status'] === 'new') {
                $base = $row['idRaw'] !== ''
                    ? 'id:'.$row['idRaw']
                    : $row['date']."\x1f".$row['amount']."\x1f".Text::normalize($desc);
                $occurrence = $seen[$base] = ($seen[$base] ?? 0) + 1;
                $row['id'] = 'csv1:'.sha1($accountGuid."\x1f".$base."\x1f".$occurrence);
                if (mb_strlen($desc) > HeaderInput::MAX_TEXT) {
                    $row['payee'] = mb_substr($desc, 0, HeaderInput::MAX_TEXT);
                }
            }
            $rows[] = $row;
        }

        return ['rows' => $rows, 'dateFormat' => $format, 'notes' => $notes];
    }
}
