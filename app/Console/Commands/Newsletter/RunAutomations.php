<?php

namespace App\Console\Commands\Newsletter;

use App\Services\AutomationRunner;
use Illuminate\Console\Command;

class RunAutomations extends Command
{
    protected $signature = 'newsletter:run-automations';

    protected $description = 'Let new people into the active automations and move everybody whose time has come to their next step';

    public function handle(AutomationRunner $runner): int
    {
        $result = $runner->tick();

        $this->components->info("{$result['entered']} entered, {$result['advanced']} moved on.");

        return self::SUCCESS;
    }
}
