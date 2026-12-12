<?php

namespace App\Gnucash\Import;

use Illuminate\Support\Facades\DB;

/**
 * Compares candidate rows with what the account already holds, as GnuCash's import matcher does:
 *   imported  this exact line was imported before (its online_id is on a split in the account) -> skip
 *   match     same amount, a few days either way, a similar description -> mark the existing one cleared
 *   maybe     same amount and date window but different descriptions -> add it, but flag the doubt
 * Every existing transaction can be claimed by at most one row, so two identical lines do not both "match" one.
 */
final class DuplicateDetector
{
    /**
     * @param  list<array<string,mixed>>  $rows
     * @return list<array<string,mixed>>
     */
    public function annotate(array $rows, string $accountGuid, int $scale, int $windowDays): array
    {
        $db = DB::connection('gnucash');
        $denom = 10 ** $scale;

        // 1. Lines imported before, whatever has been edited since.
        $known = [];
        foreach ($db->table('slots as o')->join('splits as s', 's.guid', '=', 'o.obj_guid')->join('transactions as t', 't.guid', '=', 's.tx_guid')
            ->where('o.name', 'online_id')->where('s.account_guid', $accountGuid)
            ->get(['o.string_val as id', 's.guid as split', 't.guid as tx', 't.post_date', 't.description', 's.reconcile_state as state']) as $e) {
            $known[(string) $e->id] = $e;
        }
        foreach ($rows as &$row) {
            if ($row['status'] === 'new' && isset($known[$row['id']])) {
                $e = $known[$row['id']];
                $row['status'] = 'imported';
                $row['action'] = 'skip';
                $row['match'] = $this->describe($e, 100);
                $row['reason'] = 'Imported before';
            }
        }
        unset($row);

        // 2. Likely duplicates of transactions that were typed in or imported some other way.
        $dates = array_column(array_filter($rows, fn ($r) => $r['status'] === 'new'), 'date');
        if ($dates === []) {
            return $rows;
        }
        $from = date('Y-m-d', strtotime(min($dates).' -'.$windowDays.' days'));
        $to = date('Y-m-d', strtotime(max($dates).' +'.$windowDays.' days'));
        $existing = $db->table('splits as s')->join('transactions as t', 't.guid', '=', 's.tx_guid')
            ->where('s.account_guid', $accountGuid)->whereRaw('substr(t.post_date, 1, 10) between ? and ?', [$from, $to])
            ->get(['s.guid as split', 't.guid as tx', 't.post_date', 't.description', 's.reconcile_state as state', 's.quantity_num as qn', 's.quantity_denom as qd'])
            ->all();
        $claimed = [];
        foreach ($known as $e) {
            $claimed[$e->split] = true;
        }

        $pairs = [];
        foreach ($rows as $ri => $row) {
            if ($row['status'] !== 'new') {
                continue;
            }
            foreach ($existing as $ei => $e) {
                // same amount, exactly: row.amount / 10^scale == qn / qd
                if ((int) $e->qd === 0 || $row['amount'] * (int) $e->qd !== (int) $e->qn * $denom) {
                    continue;
                }
                $days = abs((int) round((strtotime($row['date']) - strtotime(substr($e->post_date, 0, 10))) / 86400));
                if ($days > $windowDays) {
                    continue;
                }
                $sim = Text::similarity($row['payee'], (string) $e->description);
                $pairs[] = [100 - 15 * $days + 60 * $sim, $ri, $ei, $sim];
            }
        }
        usort($pairs, fn ($a, $b) => [$b[0], $a[1], $a[2]] <=> [$a[0], $b[1], $b[2]]);
        $taken = [];
        foreach ($pairs as [$score, $ri, $ei, $sim]) {
            $e = $existing[$ei];
            if (isset($taken[$ri]) || isset($claimed[$e->split]) || $score < 20) {
                continue;
            }
            $taken[$ri] = $claimed[$e->split] = true;
            // Same amount and date alone is not enough to say "already there": the descriptions must share something too.
            $likely = $score >= 70 && $sim >= 0.3;
            $rows[$ri]['status'] = $likely ? 'match' : 'maybe';
            $rows[$ri]['match'] = $this->describe($e, (int) round($score));
            // A likely match that is not cleared yet gets cleared; one that already is has nothing left to do.
            $rows[$ri]['action'] = $likely ? ($e->state === 'n' ? 'clear' : 'skip') : 'add';
            $rows[$ri]['reason'] = $likely ? 'Looks like a transaction already in the book' : 'Same amount and nearby date as an existing transaction';
        }

        return $rows;
    }

    /** @return array<string,mixed> */
    private function describe(object $e, int $score): array
    {
        return ['tx' => $e->tx, 'split' => $e->split, 'date' => substr($e->post_date, 0, 10), 'description' => (string) $e->description,
            'state' => $e->state, 'score' => $score];
    }
}
