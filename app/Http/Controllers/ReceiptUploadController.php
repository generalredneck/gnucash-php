<?php

namespace App\Http\Controllers;

use App\Gnucash\Write\BookLocked;
use App\Gnucash\Write\ConflictDetected;
use App\Gnucash\Write\TransactionWriter;
use App\Gnucash\Write\WriteRejected;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Attach or remove the receipt of one transaction. Plain form posts; the register page reloads with a notice. */
class ReceiptUploadController extends Controller
{
    private const UPLOAD_ERRORS = [
        UPLOAD_ERR_INI_SIZE => 'That file is larger than the server accepts.',
        UPLOAD_ERR_FORM_SIZE => 'That file is larger than the server accepts.',
        UPLOAD_ERR_PARTIAL => 'The upload was interrupted. Try again.',
        UPLOAD_ERR_NO_FILE => 'Choose a file to attach.',
    ];

    public function store(Request $request, string $tx, TransactionWriter $writer): RedirectResponse
    {
        $file = $request->file('receipt');
        if (! $file instanceof \Illuminate\Http\UploadedFile) {
            return $this->back()->with('receipt_error', 'Choose a file to attach.');
        }
        if (! $file->isValid()) {
            return $this->back()->with('receipt_error', self::UPLOAD_ERRORS[$file->getError()] ?? 'The upload failed. Try again.');
        }

        $had = $this->link($tx);
        try {
            $name = $writer->attachReceipt($tx, (string) $file->getRealPath());
        } catch (WriteRejected $e) {
            return $this->back()->with('receipt_error', implode(' ', $e->errors));
        } catch (BookLocked|ConflictDetected $e) {
            return $this->back()->with('receipt_error', $e->getMessage());
        } catch (\Throwable $e) {
            Log::error('Attaching a receipt failed', ['exception' => $e]);

            return $this->back()->with('receipt_error', 'Could not attach the receipt; the book was not changed. See storage/logs for details.');
        }

        return $this->back()->with('receipt_notice', ($had !== null ? 'Receipt replaced' : 'Receipt attached').": {$name}"
            .($had !== null ? " (the old file {$had} stays in the receipts folder)." : '.'));
    }

    public function destroy(string $tx, TransactionWriter $writer): RedirectResponse
    {
        try {
            $removed = $writer->detachReceipt($tx);
        } catch (WriteRejected|BookLocked|ConflictDetected $e) {
            return $this->back()->with('receipt_error', $e->getMessage());
        } catch (\Throwable $e) {
            Log::error('Removing a receipt link failed', ['exception' => $e]);

            return $this->back()->with('receipt_error', 'Could not remove the receipt link; the book was not changed.');
        }

        return $this->back()->with('receipt_notice', $removed
            ? 'Receipt link removed. The file stays in the receipts folder.'
            : 'That transaction has no receipt.');
    }

    private function link(string $tx): ?string
    {
        $v = DB::connection('gnucash')->table('slots')->where('obj_guid', $tx)->where('name', 'assoc_uri')->value('string_val');

        return is_string($v) && $v !== '' ? rawurldecode($v) : null;
    }

    private function back(): RedirectResponse
    {
        return redirect()->to(self::safeBack());
    }

    /** The page the person came from, but only if it is on this same site; otherwise the overview. */
    /** Query parameter used when a flash message cannot be stored (see bootstrap/app.php). Only fixed codes are honoured. */
    public const PROBLEM_PARAM = 'receipt_problem';

    /** The page to return to, carrying the "too large" code in its URL (no session exists yet when PHP drops the body). */
    public static function tooLargeRedirectUrl(): string
    {
        return (string) \Illuminate\Support\Uri::of(self::safeBack())->withQuery([self::PROBLEM_PARAM => 'too_large']);
    }

    public static function tooLargeMessage(): string
    {
        return 'That file is too large (the limit is '.\App\Gnucash\Receipts\ReceiptStore::describeLimit((int) config('gnucash.receipt_max_kb')).').';
    }

    /** A message for the code in the current page's URL, or null. Unknown codes show nothing; text is never taken from the URL. */
    public static function problemFromQuery(): ?string
    {
        return request()->query(self::PROBLEM_PARAM) === 'too_large' ? self::tooLargeMessage() : null;
    }

    public static function safeBack(): string
    {
        $previous = url()->previous();
        $p = parse_url($previous);
        $here = parse_url(url('/'));
        $same = ($p['host'] ?? null) === ($here['host'] ?? null) && ($p['port'] ?? null) === ($here['port'] ?? null)
            && in_array($p['scheme'] ?? null, ['http', 'https'], true);

        return $same ? $previous : url('/');
    }
}
