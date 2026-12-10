<?php

namespace App\Console\Commands\Supervisor;

use App\Services\Supervisor\TechnicianStatusService;
use Illuminate\Console\Command;

class RestoreTechnicianSuspensionsCommand extends Command
{
    protected $signature = 'supervisors:restore-suspensions';

    protected $description = 'Reactivate technicians whose temporary suspension ended (only if untouched since)';

    public function handle(): int
    {
        $this->info('Restored: ' . TechnicianStatusService::restoreDue());

        return self::SUCCESS;
    }
}
