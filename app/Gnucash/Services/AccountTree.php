<?php

namespace App\Gnucash\Services;

use App\Gnucash\Models\Account;
use App\Gnucash\Models\Book;
use App\Gnucash\Support\AccountType;
use App\Gnucash\Support\Amount;
use RuntimeException;

/**
 * Builds the visible account tree (excluding the root and the scheduled-transaction
 * template tree), with full names and exact rolled-up balances.
 */
class AccountTree
{
    public function __construct(private BalanceCalculator $balances) {}

    /**
     * @param  ?string  $asOf  only count transactions posted on or before this date
     * @param  ?string  $from  only count transactions posted on or after this date (period activity)
     * @return array<string, AccountNode> keyed by guid, in depth-first display order
     */
    public function load(?string $asOf = null, ?string $from = null): array
    {
        $book = Book::query()->first() ?? throw new RuntimeException('No book row found.');
        $rows = Account::query()->orderBy('name')->get()->keyBy('guid');

        $templateGuids = $this->descendantsOf($rows, $book->root_template_guid);
        $rootGuid = $book->root_account_guid;

        /** @var array<string, AccountNode> $nodes */
        $nodes = [];
        $byParent = [];
        foreach ($rows as $guid => $a) {
            if ($guid === $rootGuid || $guid === $book->root_template_guid || isset($templateGuids[$guid])) {
                continue;
            }
            $byParent[$a->parent_guid ?? ''][] = $guid;
        }

        // Top-level accounts: assets, liabilities, income, expenses, equity (then by name).
        // GnuCash's auto-created Imbalance-*/Orphan-* accounts are BANK-typed but are
        // data-quality flags, not assets, so they sort last.
        if (isset($byParent[$rootGuid])) {
            $rank = fn (string $g) => preg_match('/^(Imbalance|Orphan)-/', $rows[$g]->name)
                ? 9 : AccountType::from($rows[$g]->account_type)->rank();
            usort($byParent[$rootGuid], fn ($x, $y) => [$rank($x), $rows[$x]->name] <=> [$rank($y), $rows[$y]->name]);
        }

        $sums = $this->balances->byAccount($asOf, $from);

        $walk = function (string $parentGuid, string $prefix, int $depth) use (&$walk, &$nodes, $byParent, $rows, $sums): void {
            foreach ($byParent[$parentGuid] ?? [] as $guid) {
                $a = $rows[$guid];
                $full = $prefix === '' ? $a->name : $prefix.':'.$a->name;
                $node = new AccountNode(
                    $guid, $a->name, $full, AccountType::from($a->account_type),
                    (bool) $a->placeholder, (bool) $a->hidden, $parentGuid === '' ? null : $parentGuid, $depth,
                    self::scaleFor((int) $a->commodity_scu),
                );
                if (isset($sums[$guid])) {
                    $node->balance = $sums[$guid]['balance'];
                    $node->splitCount = $sums[$guid]['count'];
                }
                $nodes[$guid] = $node;
                $walk($guid, $full, $depth + 1);
            }
        };
        $walk($rootGuid, '', 0);

        // Roll balances up: children appear after parents in $nodes, so iterate in reverse.
        foreach ($nodes as $node) {
            $node->totalBalance = $node->balance;
        }
        foreach (array_reverse($nodes, true) as $node) {
            if ($node->parentGuid !== null && isset($nodes[$node->parentGuid])) {
                $parent = $nodes[$node->parentGuid];
                $parent->totalBalance = $parent->totalBalance->add($node->totalBalance);
                $parent->children[] = $node;
            }
        }
        foreach ($nodes as $node) {
            $node->children = array_reverse($node->children);
        }

        return $nodes;
    }

    /** commodity_scu 100 => 2 decimal places; anything that is not a power of ten falls back to 2. */
    public static function scaleFor(int $scu): int
    {
        return ($scu >= 1 && preg_match('/^10*$/', (string) $scu)) ? strlen((string) $scu) - 1 : 2;
    }

    /** @return array<string, true> */
    private function descendantsOf($rows, string $rootGuid): array
    {
        $found = [];
        $stack = [$rootGuid];
        $children = [];
        foreach ($rows as $a) {
            $children[$a->parent_guid ?? ''][] = $a->guid;
        }
        while ($stack) {
            $g = array_pop($stack);
            foreach ($children[$g] ?? [] as $c) {
                $found[$c] = true;
                $stack[] = $c;
            }
        }

        return $found;
    }
}
