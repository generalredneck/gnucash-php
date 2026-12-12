<?php

namespace App\Gnucash\Write;

use App\Gnucash\Import\AmountParser;
use App\Gnucash\Reconcile\ReconcileService;
use DateTimeImmutable;
use Illuminate\Database\Connection;

/**
 * Applies a reconciliation, the way GnuCash's reconcile window does, as one guarded change:
 *
 *   save progress   ticked splits become cleared (c), un-ticked cleared ones go back to not cleared (n)
 *   finish          ticked splits become reconciled (y), dated the statement date; everything else is left as it was.
 *                   Refused unless the starting balance plus the ticked splits equals the statement's ending balance.
 *
 * Only splits of this account that are not yet reconciled and are dated on or before the statement date can be ticked.
 * Reconciled splits are never changed here (and the register and editors refuse to change them too).
 */
class ReconcileWriter
{
    private const NEUTRAL_TIME = '10:59:00';       // GnuCash's time of day for a date

    private const EPOCH = '1970-01-01 00:00:00';

    public function __construct(private ReconcileService $service, private WriteGate $gate) {}

    public function unavailableReason(): ?string
    {
        return $this->gate->unavailableReason();
    }

    /**
     * @param  list<string>  $checked  split guids ticked on the page
     * @param  string  $ending  the statement's ending balance, as the account shows it (a liability's balance owed is positive)
     * @return array{reconciled: int, cleared: int, unmarked: int}
     */
    public function apply(string $accountGuid, string $token, string $statementDate, string $ending, array $checked, bool $finish): array
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $statementDate);
        if ($d === false || $d->format('Y-m-d') !== $statementDate || (int) $d->format('Y') < 1971 || (int) $d->format('Y') > 2100) {
            throw WriteRejected::because('Enter a valid statement date.', 'date');
        }
        $checked = array_values(array_unique(array_filter($checked, fn ($g) => is_string($g) && preg_match('/^[0-9a-f]{32}$/', $g))));
        $endingRaw = null;
        if ($finish || trim($ending) !== '') {
            [$norm, $err] = AmountParser::parse($ending);
            if ($err !== null || $norm === null) {
                throw WriteRejected::because($err ?? 'Enter the statement\'s ending balance.', 'ending');
            }
        }

        return $this->gate->run(function (Connection $db) use ($accountGuid, $token, $statementDate, $ending, $checked, $finish) {
            $data = $this->service->load($accountGuid, $db);
            if ($data['token'] !== $token) {
                throw new ConflictDetected('This account was changed since you opened the reconcile page (in GnuCash, the register or another tab). Reload the page and try again.');
            }
            $byGuid = [];
            foreach ($data['rows'] as $r) {
                $byGuid[$r['g']] = $r;
            }
            $sum = 0;
            foreach ($checked as $g) {
                $r = $byGuid[$g] ?? throw WriteRejected::because('A ticked transaction is not an unreconciled split of this account.');
                if ($r['d'] > $statementDate) {
                    throw WriteRejected::because("A ticked transaction ({$r['d']}) is dated after the statement date.");
                }
                $sum += $r['a'];
            }

            if ($finish) {
                [$norm] = AmountParser::parse($ending);
                [$minor, $err] = AmountParser::toMinor((string) $norm, $data['scale']);
                if ($minor === null) {
                    throw WriteRejected::because($err ?? 'Enter the statement\'s ending balance.', 'ending');
                }
                $endingRaw = $data['account']->type->isCreditNatured() ? -$minor : $minor;
                $difference = $endingRaw - ($data['start'] + $sum);
                if ($difference !== 0) {
                    throw WriteRejected::because('The difference is not zero, so the account cannot be marked reconciled yet.');
                }
            }

            $now = gmdate('Y-m-d H:i:s');
            $want = array_flip($checked);
            $reconciled = $cleared = $unmarked = 0;
            foreach ($data['rows'] as $r) {
                $ticked = isset($want[$r['g']]);
                if ($ticked && $finish) {
                    $db->table('splits')->where('guid', $r['g'])->update(['reconcile_state' => 'y', 'reconcile_date' => $statementDate.' '.self::NEUTRAL_TIME]);
                    $reconciled++;
                } elseif ($ticked && $r['s'] === 'n') {
                    $db->table('splits')->where('guid', $r['g'])->update(['reconcile_state' => 'c', 'reconcile_date' => $now]);
                    $cleared++;
                } elseif (! $finish && ! $ticked && $r['s'] === 'c' && $r['d'] <= $statementDate) {
                    // Saving progress: un-ticked means "not cleared" again (as GnuCash's Postpone does), for splits on or before
                    // the statement date. Finishing never un-clears anything: what was not ticked stays as it was.
                    $db->table('splits')->where('guid', $r['g'])->update(['reconcile_state' => 'n', 'reconcile_date' => self::EPOCH]);
                    $unmarked++;
                }
            }

            return ['reconciled' => $reconciled, 'cleared' => $cleared, 'unmarked' => $unmarked];
        });
    }
}
