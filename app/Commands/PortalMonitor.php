<?php

namespace App\Commands;

use App\Libraries\Portal_monitor;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

final class PortalMonitor extends BaseCommand
{
    protected $group = 'Operations';
    protected $name = 'portal:monitor';
    protected $description = 'Show portal events in the last 15 minutes. Exit 1 for alerts and 2 for degraded logging.';

    public function run(array $params)
    {
        $summary = Portal_monitor::summary();
        CLI::write(json_encode($summary, JSON_THROW_ON_ERROR));
        return $summary['status'] === 'degraded' ? 2 : ($summary['alerts'] ? 1 : 0);
    }
}
