<?php

namespace App\Http\Controllers;

use App\Gnucash\Models\Transaction;
use App\Gnucash\Health\HealthService;
use App\Gnucash\Services\AccountTree;
use App\Gnucash\Services\ReceiptResolver;
use App\Gnucash\Support\Amount;
use Illuminate\Support\Facades\DB;

class OverviewController extends Controller
{
    public function __invoke(AccountTree $tree, ReceiptResolver $receipts, HealthService $health)
    {
        $nodes = $tree->load();

        $assets = $liabilities = Amount::zero();
        $groups = [];
        foreach ($nodes as $n) {
            if ($n->depth !== 0) {
                continue;
            }
            $groups[] = $n;
            if ($n->type->rank() === 0 && ! preg_match('/^(Imbalance|Orphan)-/', $n->name)) {
                $assets = $assets->add($n->totalBalance);
            } elseif ($n->type->rank() === 1) {
                $liabilities = $liabilities->add($n->totalBalance);
            }
        }

        $flags = array_values(array_filter($nodes, fn ($n) => preg_match('/^(Imbalance|Orphan)-/', $n->name) && $n->splitCount > 0));

        $stored = DB::connection('gnucash')->table('slots')->where('name', 'assoc_uri')->distinct()->pluck('string_val');
        $found = $stored->filter(fn ($s) => $receipts->exists($s))->count();

        return view('overview', [
            'nodes' => $nodes,
            'groups' => $groups,
            'assets' => $assets,
            'liabilities' => $liabilities,
            'netWorth' => $assets->add($liabilities),
            'flags' => $flags,
            'health' => HealthService::summarize($health->run()),
            'transactionCount' => Transaction::count(),
            'receiptsFound' => $found,
            'receiptsTotal' => $stored->count(),
        ]);
    }
}
