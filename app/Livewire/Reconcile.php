<?php

namespace App\Livewire;

use App\Gnucash\Reconcile\ReconcileService;
use App\Gnucash\Write\BookLocked;
use App\Gnucash\Write\ConflictDetected;
use App\Gnucash\Write\ReconcileWriter;
use App\Gnucash\Write\WriteRejected;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Reconcile one account against a statement, as GnuCash's reconcile window does: enter the statement date and ending
 * balance, tick the splits that appear on the statement, and finish when the difference is zero.
 *
 * Ticking and the running difference happen in the browser (public/js/reconcile.js); this component lists the
 * unreconciled splits once and hands the ticked ones to ReconcileWriter, which checks everything again.
 */
#[Layout('layouts.app')]
class Reconcile extends Component
{
    #[Locked]
    public string $guid = '';

    public ?string $failure = null;

    public function mount(string $guid, ReconcileService $service): void
    {
        $this->guid = $guid;
        try {
            $service->load($guid);
        } catch (WriteRejected $e) {
            abort(404, implode(' ', $e->errors));
        }
    }

    /**
     * @param  list<string>  $checked
     */
    public function apply(string $token, string $date, string $ending, array $checked, bool $finish): void
    {
        $this->failure = null;
        try {
            $r = app(ReconcileWriter::class)->apply($this->guid, $token, $date, $ending, array_slice($checked, 0, 20000), $finish);
        } catch (WriteRejected $e) {
            $this->failure = implode(' ', $e->errors);

            return;
        } catch (BookLocked|ConflictDetected $e) {
            $this->failure = $e->getMessage();

            return;
        } catch (\Throwable $e) {
            Log::error('Reconcile failed', ['exception' => $e]);
            $this->failure = 'The reconciliation failed and the book was not changed. See storage/logs for details.';

            return;
        }
        if ($finish) {
            session()->flash('reconcile_notice', "Reconciled {$r['reconciled']} transaction".($r['reconciled'] === 1 ? '' : 's').", statement date {$date}.");
            $this->redirectRoute('accounts.show', ['guid' => $this->guid]);

            return;
        }
        $bits = ["{$r['cleared']} newly cleared", "{$r['unmarked']} no longer cleared"];
        session()->flash('reconcile_notice', 'Progress saved: '.implode(', ', $bits).'.');
        $this->redirectRoute('reconcile', ['guid' => $this->guid]);
    }

    public function render()
    {
        $data = app(ReconcileService::class)->load($this->guid);
        $account = $data['account'];

        return view('livewire.reconcile', [
            'account' => $account,
            'data' => $data,
            'unavailable' => app(ReconcileWriter::class)->unavailableReason(),
            'labels' => $account->type->columnLabels(),
            'config' => [
                'rows' => array_map(fn ($r) => ['g' => $r['g'], 'd' => $r['d'], 'n' => $r['n'], 'desc' => $r['desc'], 'memo' => $r['memo'], 'a' => $r['a']], $data['rows']),
                'start' => $data['start'], 'scale' => $data['scale'], 'credit' => $account->type->isCreditNatured(),
                'checked' => (object) array_fill_keys(array_column(array_filter($data['rows'], fn ($r) => $r['s'] === 'c'), 'g'), true),
            ],
        ]);
    }
}
