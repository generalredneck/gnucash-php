<?php

namespace App\Http\Controllers;

use App\Gnucash\Import\ImportFiles;
use App\Gnucash\Import\PresetStore;
use App\Gnucash\Write\WriteRejected;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;

/** The import start page, the CSV upload and the saved-settings upload. The review itself is the ImportWizard component. */
class ImportController extends Controller
{
    private const UPLOAD_ERRORS = [
        UPLOAD_ERR_INI_SIZE => 'That file is larger than the server accepts.',
        UPLOAD_ERR_FORM_SIZE => 'That file is larger than the server accepts.',
        UPLOAD_ERR_PARTIAL => 'The upload was interrupted. Try again.',
        UPLOAD_ERR_NO_FILE => 'Choose a file first.',
    ];

    public function index(PresetStore $presets)
    {
        return view('import.index', ['presets' => $presets->all()]);
    }

    public function upload(Request $request, ImportFiles $files): RedirectResponse
    {
        $file = $request->file('csv');
        if (! $file instanceof UploadedFile) {
            return $this->back()->with('import_error', 'Choose a CSV file.');
        }
        if (! $file->isValid()) {
            return $this->back()->with('import_error', self::UPLOAD_ERRORS[$file->getError()] ?? 'The upload failed. Try again.');
        }
        try {
            $token = $files->store((string) $file->getRealPath(), $file->getClientOriginalName());
        } catch (WriteRejected $e) {
            return $this->back()->with('import_error', implode(' ', $e->errors));
        }

        return redirect()->route('import.show', $token);
    }

    public function importPresets(Request $request, PresetStore $presets): RedirectResponse
    {
        $file = $request->file('gcm');
        if (! $file instanceof UploadedFile || ! $file->isValid()) {
            return $this->back()->with('import_error', $file instanceof UploadedFile ? (self::UPLOAD_ERRORS[$file->getError()] ?? 'The upload failed. Try again.') : 'Choose the GnuCash settings file (it ends in .gcm).');
        }
        try {
            $r = $presets->importGnucash((string) file_get_contents((string) $file->getRealPath()));
        } catch (WriteRejected $e) {
            return $this->back()->with('import_error', implode(' ', $e->errors));
        } catch (\Throwable $e) {
            Log::error('Importing GnuCash settings failed', ['exception' => $e]);

            return $this->back()->with('import_error', 'Those settings could not be imported. See storage/logs for details.');
        }
        $msg = 'Imported '.count($r['imported']).' saved setting'.(count($r['imported']) === 1 ? '' : 's').': '.implode(', ', $r['imported']).'.';
        foreach ($r['skipped'] as $name => $why) {
            $msg .= " Skipped \"{$name}\": {$why}";
        }
        foreach ($r['notes'] as $name => $notes) {
            $msg .= " \"{$name}\": ".implode(' ', $notes);
        }

        return $this->back()->with('import_notice', $msg);
    }

    public function deletePreset(Request $request, PresetStore $presets): RedirectResponse
    {
        $name = $request->input('name');
        if (is_string($name) && $name !== '' && $presets->get($name) !== null) {
            $presets->delete($name);

            return $this->back()->with('import_notice', "Deleted the saved settings \"{$name}\".");
        }

        return $this->back();
    }

    private function back(): RedirectResponse
    {
        return redirect()->route('import');
    }
}
