<?php

namespace App\Gnucash\Import;

use App\Gnucash\Services\AccountTree;
use App\Gnucash\Write\WriteRejected;

/** File + mapping + target account in; a reviewable plan out (one row per line, with duplicates and suggestions marked). */
final class ImportPlanner
{
    public function __construct(
        private RowParser $parser,
        private DuplicateDetector $duplicates,
    ) {}

    /**
     * @return array{rows: list<array<string,mixed>>, notes: list<string>, counts: array<string,int>, delimiter: string,
     *               encoding: string, dateFormat: ?string, scale: int, account: string}
     */
    public function plan(string $bytes, ImportMapping $m, string $accountGuid): array
    {
        if (($problems = $m->problems()) !== []) {
            throw WriteRejected::because(implode(' ', $problems), 'mapping');
        }
        $nodes = app(AccountTree::class)->load();
        $account = $nodes[$accountGuid] ?? throw WriteRejected::because('That account no longer exists.', 'account');
        if ($account->placeholder) {
            throw WriteRejected::because('That account is a placeholder and cannot hold transactions.', 'account');
        }

        $file = CsvReader::read($bytes, $m->delimiter, $m->encoding);
        $parsed = $this->parser->parse($file['records'], $m, $account->scale, $nodes, $accountGuid, (int) config('gnucash.import_max_rows'));
        $rows = $this->duplicates->annotate($parsed['rows'], $accountGuid, $account->scale, max(0, (int) config('gnucash.import_match_days')));

        $suggester = CategorySuggester::forAccount($accountGuid, $nodes);
        foreach ($rows as &$row) {
            if ($row['status'] === 'new' && $row['category'] === '') {
                $s = $suggester->suggest($row['payee'], $row['amount'] >= 0 ? 1 : -1);
                if ($s !== null && isset($nodes[$s['guid']])) {
                    $row['category'] = $nodes[$s['guid']]->fullname;
                    $row['suggestion'] = ['confidence' => $s['confidence'], 'basis' => $s['basis']];
                }
            }
        }
        unset($row);

        return [
            'rows' => $rows, 'notes' => $parsed['notes'], 'counts' => self::counts($rows), 'delimiter' => $file['delimiter'],
            'encoding' => $file['encoding'], 'dateFormat' => $parsed['dateFormat'], 'scale' => $account->scale, 'account' => $accountGuid,
        ];
    }

    /** @param list<array<string,mixed>> $rows @return array<string,int> */
    public static function counts(array $rows): array
    {
        $c = ['new' => 0, 'imported' => 0, 'match' => 0, 'maybe' => 0, 'skipped' => 0, 'error' => 0];
        foreach ($rows as $r) {
            $c[$r['status']]++;
        }

        return $c;
    }
}
