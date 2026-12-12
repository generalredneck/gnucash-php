<?php

namespace App\Http\Controllers;

use App\Gnucash\Services\ReceiptResolver;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ReceiptController extends Controller
{
    /** Only images and PDFs are shown inline; everything else downloads. */
    private const INLINE = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'application/pdf'];

    public function show(Request $request, ReceiptResolver $receipts): BinaryFileResponse
    {
        $stored = (string) $request->query('f', '');
        $path = $receipts->pathFor($stored);
        abort_if($path === null, 404);

        $mime = mime_content_type($path) ?: 'application/octet-stream';
        $inline = in_array($mime, self::INLINE, true);

        return response()->file($path, [
            'Content-Type' => $inline ? $mime : 'application/octet-stream',
            'Content-Disposition' => ($inline ? 'inline' : 'attachment')."; filename*=UTF-8''".rawurlencode(basename($path)),
            'X-Content-Type-Options' => 'nosniff',
            // The file is user data, never a page: forbid scripts and framing of anything it contains.
            'Content-Security-Policy' => "sandbox; default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'",
            'Cache-Control' => 'private, max-age=300',
        ]);
    }
}
