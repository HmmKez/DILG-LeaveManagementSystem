<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class ForfeitMandatoryLeave extends Command
{
    protected $signature = 'forfeit-mandatory';
    protected $description = 'Explain the replacement for the retired mandatory leave forfeiture command';

    public function handle(): int
    {
        $this->info('Mandatory Leave resets through leave:reset-yearly on January 1, Manila time.');
        return self::SUCCESS;
    }
}
