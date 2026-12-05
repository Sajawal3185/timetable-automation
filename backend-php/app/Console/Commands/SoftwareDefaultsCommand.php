<?php

namespace App\Console\Commands;

use App\Services\SoftwareDefaults;
use Illuminate\Console\Command;

class SoftwareDefaultsCommand extends Command
{
    protected $signature = 'software:defaults';

    protected $description = "Add the Archive's starting software list (tools already there are left alone)";

    public function handle(): int
    {
        $done = SoftwareDefaults::import();
        $this->info("Software list: {$done['added']} tools added, {$done['existing']} were already there.");

        return self::SUCCESS;
    }
}
