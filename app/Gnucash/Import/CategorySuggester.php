<?php

namespace App\Gnucash\Import;

use App\Gnucash\Services\AccountNode;
use Illuminate\Support\Facades\DB;

/**
 * Suggests the other account for a bank line from how similar lines were filed before: the account's own history
 * plus what GnuCash itself learned (its "import-map-bayes" entries). A small naive-Bayes over the words of the
 * description, plus the direction of the money; or, when the same description was seen before, what it was filed under.
 */
final class CategorySuggester
{
    public const MIN_CONFIDENCE = 0.6;

    /** @var array<string, array<string,int>> word => account guid => times seen together */
    private array $wordCat = [];

    /** @var array<string,int> account guid => lines filed under it */
    private array $catDocs = [];

    /** @var array<string, array{0:int,1:int}> account guid => [times money went out, times it came in] in the history */
    private array $direction = [];

    /** @var array<string, array<string,int>> whole normalized description => account guid => times */
    private array $exact = [];

    /** One filed line: its description, the account it went to, and whether money came in (+1) or went out (-1). */
    public function add(string $description, string $accountGuid, int $sign): void
    {
        foreach (array_unique(Text::words($description)) as $w) {
            $this->wordCat[$w][$accountGuid] = ($this->wordCat[$w][$accountGuid] ?? 0) + 1;
        }
        $this->catDocs[$accountGuid] = ($this->catDocs[$accountGuid] ?? 0) + 1;
        $this->direction[$accountGuid] ??= [0, 0];
        $this->direction[$accountGuid][$sign >= 0 ? 1 : 0]++;
        if (($norm = Text::normalize($description)) !== '') {
            $this->exact[$norm][$accountGuid] = ($this->exact[$norm][$accountGuid] ?? 0) + 1;
        }
    }

    /** A word GnuCash learned went to an account $count times. */
    public function addLearned(string $rawWord, string $accountGuid, int $count): void
    {
        $w = Text::words($rawWord)[0] ?? '';
        if ($w === '' || $count < 1) {
            return;
        }
        $this->wordCat[$w][$accountGuid] = ($this->wordCat[$w][$accountGuid] ?? 0) + $count;
        $this->catDocs[$accountGuid] = max($this->catDocs[$accountGuid] ?? 0, $this->wordCat[$w][$accountGuid]);
    }

    /** @return ?array{guid:string, confidence:float, basis:string} */
    public function suggest(string $description, int $sign): ?array
    {
        $norm = Text::normalize($description);
        if ($norm !== '' && isset($this->exact[$norm])) {
            $counts = $this->exact[$norm];
            arsort($counts);
            $guid = (string) array_key_first($counts);
            $share = $counts[$guid] / array_sum($counts);
            if ($share >= 0.5) {
                return ['guid' => $guid, 'confidence' => round($share, 2), 'basis' => 'the same description before'];
            }
        }
        $words = array_values(array_filter(array_unique(Text::words($description)), fn ($w) => isset($this->wordCat[$w])));
        if ($words === []) {
            return null;
        }
        $docs = max(1, array_sum($this->catDocs));
        $cats = [];
        foreach ($words as $w) {
            foreach (array_keys($this->wordCat[$w] ?? []) as $c) {
                $cats[$c] = true;
            }
        }
        $scores = [];
        foreach (array_keys($cats) as $c) {
            $n = $this->catDocs[$c];
            $s = log(($n + 1) / ($docs + count($cats)));
            // Which way the money went counts a little, but only where there is history of it: a word GnuCash learned
            // carries no direction, and must not be outvoted by one.
            [$out, $in] = $this->direction[$c] ?? [0, 0];
            $s += log((($sign >= 0 ? $in : $out) + 1) / ($out + $in + 2));
            foreach ($words as $w) {
                $s += log((($this->wordCat[$w][$c] ?? 0) + 0.5) / ($n + 1));
            }
            $scores[$c] = $s;
        }
        arsort($scores);
        $top = (string) array_key_first($scores);
        $max = $scores[$top];
        $sum = array_sum(array_map(fn ($s) => exp($s - $max), $scores));
        $confidence = 1 / $sum;

        return $confidence >= self::MIN_CONFIDENCE
            ? ['guid' => $top, 'confidence' => round($confidence, 2), 'basis' => 'similar descriptions before']
            : null;
    }

    /**
     * Trained on the account's own two-split history (newest 5,000) and GnuCash's learned words for it.
     * Imbalance/Orphan accounts and placeholders are never suggested.
     *
     * @param  array<string,AccountNode>  $nodes
     */
    public static function forAccount(string $accountGuid, array $nodes): self
    {
        $ok = fn (?string $g) => $g !== null && isset($nodes[$g]) && ! $nodes[$g]->placeholder && ! preg_match('/^(Imbalance|Orphan)-/', $nodes[$g]->name);
        $me = new self;
        $db = DB::connection('gnucash');
        $history = $db->table('splits as s')->join('transactions as t', 't.guid', '=', 's.tx_guid')
            ->join('splits as o', fn ($j) => $j->on('o.tx_guid', '=', 't.guid')->whereColumn('o.guid', '!=', 's.guid'))
            ->where('s.account_guid', $accountGuid)
            ->whereRaw('(select count(*) from splits x where x.tx_guid = t.guid) = 2')
            ->orderByDesc('t.post_date')->limit(5000)
            ->get(['t.description', 'o.account_guid as other', 's.value_num as sign']);
        foreach ($history as $h) {
            if ($ok($h->other) && (string) $h->description !== '') {
                $me->add((string) $h->description, $h->other, (int) $h->sign >= 0 ? 1 : -1);
            }
        }
        foreach ($db->table('slots')->where('obj_guid', $accountGuid)->where('name', 'like', 'import-map-bayes/%')->get(['name', 'int64_val']) as $s) {
            // "import-map-bayes/<word>/<account guid>": the word itself may contain slashes, the guid never does
            if (preg_match('#^import-map-bayes/(.+)/([0-9a-f]{32})$#s', (string) $s->name, $m) && $ok($m[2])) {
                $me->addLearned($m[1], $m[2], (int) $s->int64_val);
            }
        }

        return $me;
    }
}
