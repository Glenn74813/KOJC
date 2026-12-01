<?php

namespace App\Console\Commands;

use App\Services\Credentials\KeyStore;
use Illuminate\Console\Command;

class GenerateSigningKey extends Command
{
    protected $signature = 'ems:keys:generate {purpose : ticket | walkin | bundle}';

    protected $description = 'Generate an Ed25519 signing key. Run `ticket` on the CLOUD only; `walkin` and `bundle` on on-site servers.';

    public function handle(KeyStore $keys): int
    {
        $purpose = $this->argument('purpose');
        if ($purpose === 'ticket' && str_starts_with(config('ems.origin'), 'onsite')) {
            $this->error('The ticket signing key must only exist on the cloud server.');

            return self::FAILURE;
        }
        $key = $keys->generate($purpose);
        $this->info("Generated {$purpose} key kid={$key->kid}. Private key saved under ".config('ems.keys_path'));
        $this->line('Public key: '.$key->public_key);

        return self::SUCCESS;
    }
}
