<?php

namespace App\Authentication;

use App\Authentication\Otp\OneTimeCodes;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

// Daily (scheduled by the provider when a phone method or reset by code is enabled): deletes one-time codes that
// expired more than a day ago.
class PruneCodesCommand extends Command
{
    protected $signature = 'auth:prune-codes';

    protected $description = 'Delete expired one-time sign-in and reset codes';

    public function handle(OneTimeCodes $codes): int
    {
        if (! Schema::connection(config('authentication.otp.connection'))->hasTable(config('authentication.otp.table', 'auth_otp_codes'))) {
            $this->warn('No '.config('authentication.otp.table', 'auth_otp_codes').' table: nothing to prune.');

            return self::SUCCESS;
        }

        $this->info('Deleted '.$codes->prune().' expired codes.');

        return self::SUCCESS;
    }
}
