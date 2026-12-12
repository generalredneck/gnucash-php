<?php

namespace App\Gnucash\Import;

use App\Gnucash\Write\WriteRejected;

/**
 * The importer's own saved settings (not part of the book): a small JSON file under storage/app/private/import/.
 * Written atomically, so a crash cannot leave half a file; read defensively, so a hand-edited file cannot break the page.
 */
final class PresetStore
{
    public const MAX_PRESETS = 100;

    public function path(): string
    {
        return rtrim((string) config('gnucash.import_dir'), '/').'/presets.json';
    }

    /** @return array{presets: array<string,array<string,mixed>>, lastUsed: array<string,string>} */
    private function load(): array
    {
        $raw = is_file($this->path()) ? @file_get_contents($this->path()) : false;
        $data = $raw === false ? [] : json_decode($raw, true);
        $data = is_array($data) ? $data : [];
        $presets = [];
        foreach (is_array($data['presets'] ?? null) ? $data['presets'] : [] as $name => $a) {
            if (is_array($a) && is_string($name) && $name !== '') {
                $presets[$name] = ImportMapping::fromArray($a + ['name' => $name])->toArray();
            }
        }
        $last = array_filter(is_array($data['lastUsed'] ?? null) ? $data['lastUsed'] : [], fn ($v, $k) => is_string($k) && is_string($v) && isset($presets[$v]), ARRAY_FILTER_USE_BOTH);

        return ['presets' => $presets, 'lastUsed' => $last];
    }

    /** @param array{presets: array<string,array<string,mixed>>, lastUsed: array<string,string>} $data */
    private function save(array $data): void
    {
        $dir = dirname($this->path());
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw WriteRejected::because('The folder for saved import settings cannot be created.', 'preset');
        }
        $tmp = $this->path().'.'.bin2hex(random_bytes(4)).'.tmp';
        if (@file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX) === false
            || ! @rename($tmp, $this->path())) {
            @unlink($tmp);
            throw WriteRejected::because('The saved import settings could not be written.', 'preset');
        }
    }

    /** @return array<string,ImportMapping> keyed by name, in alphabetical order */
    public function all(): array
    {
        $out = [];
        foreach ($this->load()['presets'] as $name => $a) {
            $out[$name] = ImportMapping::fromArray($a);
        }
        ksort($out, SORT_NATURAL | SORT_FLAG_CASE);

        return $out;
    }

    public function get(string $name): ?ImportMapping
    {
        $a = $this->load()['presets'][$name] ?? null;

        return $a === null ? null : ImportMapping::fromArray($a);
    }

    /** Saves (or replaces) a preset under its name. */
    public function put(ImportMapping $mapping): void
    {
        $name = trim($mapping->name);
        if ($name === '') {
            throw WriteRejected::because('Give the settings a name.', 'preset');
        }
        $data = $this->load();
        if (! isset($data['presets'][$name]) && count($data['presets']) >= self::MAX_PRESETS) {
            throw WriteRejected::because('There are too many saved settings; delete some first.', 'preset');
        }
        $mapping->name = $name;
        $data['presets'][$name] = $mapping->toArray();
        $this->save($data);
    }

    public function delete(string $name): void
    {
        $data = $this->load();
        unset($data['presets'][$name]);
        $data['lastUsed'] = array_filter($data['lastUsed'], fn ($v) => $v !== $name);
        $this->save($data);
    }

    public function remember(string $accountGuid, string $name): void
    {
        $data = $this->load();
        if (isset($data['presets'][$name])) {
            $data['lastUsed'][$accountGuid] = $name;
            $this->save($data);
        }
    }

    /** The preset last used for an account, or the only preset tied to it. */
    public function forAccount(string $accountGuid): ?ImportMapping
    {
        $data = $this->load();
        $name = $data['lastUsed'][$accountGuid] ?? null;
        if ($name === null) {
            $tied = array_keys(array_filter($data['presets'], fn ($a) => ($a['accountGuid'] ?? null) === $accountGuid));
            $name = count($tied) === 1 ? $tied[0] : null;
        }

        return $name === null ? null : $this->get($name);
    }

    /**
     * Imports the presets found in a GnuCash state file, replacing any with the same name.
     *
     * @return array{imported: list<string>, skipped: array<string,string>, notes: array<string,list<string>>}
     */
    public function importGnucash(string $contents): array
    {
        if (strlen($contents) > GnucashPresets::MAX_BYTES) {
            throw WriteRejected::because('That file is too large to be a GnuCash settings file.', 'preset');
        }
        $found = GnucashPresets::read($contents);
        if ($found['presets'] === [] && $found['skipped'] === []) {
            throw WriteRejected::because('No saved CSV import settings were found in that file. It should be a GnuCash state file ending in .gcm, and the settings are saved there once you have used "Save Settings" in GnuCash\'s CSV import.', 'preset');
        }
        $imported = [];
        foreach ($found['presets'] as $m) {
            $this->put($m);
            $imported[] = $m->name;
        }

        return ['imported' => $imported, 'skipped' => $found['skipped'], 'notes' => $found['notes']];
    }
}
