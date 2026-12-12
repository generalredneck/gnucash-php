<?php

namespace App\Console\Commands;

use App\Gnucash\Auth\Gatekeeper;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

class GnucashSetPassword extends Command
{
    protected $signature = 'gnucash:set-password
        {--print : only print the hash (for a secrets manager) instead of writing it to .env}
        {--env-file= : the env file to update (default: .env in the project)}';

    protected $description = 'Set the login password (stored as a bcrypt hash in .env). Changing it logs out every session.';

    public function handle(): int
    {
        $password = (string) $this->secret('New password');
        if ($problem = Gatekeeper::weakness($password)) {
            $this->components->error($problem);

            return self::FAILURE;
        }
        if ($password !== (string) $this->secret('Type it again')) {
            $this->components->error('The two passwords differ. Nothing was changed.');

            return self::FAILURE;
        }
        $hash = Hash::driver('bcrypt')->make($password);

        if ($this->option('print')) {
            $this->line("GNUCASH_PASSWORD_HASH='{$hash}'");

            return self::SUCCESS;
        }

        $file = (string) ($this->option('env-file') ?: base_path('.env'));
        if (! is_file($file) || ! is_writable($file)) {
            $this->components->error("Cannot write {$file}. Re-run with --print and put the line in your environment yourself.");

            return self::FAILURE;
        }
        $line = "GNUCASH_PASSWORD_HASH='{$hash}'";   // single quotes: the hash is full of $ signs
        $text = (string) file_get_contents($file);
        $text = preg_match('/^GNUCASH_PASSWORD_HASH=.*$/m', $text)
            ? preg_replace_callback('/^GNUCASH_PASSWORD_HASH=.*$/m', fn () => $line, $text, 1)
            : rtrim($text, "\n")."\n\n# Login (set by php artisan gnucash:set-password)\n{$line}\n";
        $tmp = $file.'.tmp'.getmypid();
        if (file_put_contents($tmp, $text) === false || ! rename($tmp, $file)) {
            @unlink($tmp);
            $this->components->error("Could not update {$file}.");

            return self::FAILURE;
        }
        $this->components->info('Password set. Everyone who was logged in has been logged out.');

        return self::SUCCESS;
    }
}
