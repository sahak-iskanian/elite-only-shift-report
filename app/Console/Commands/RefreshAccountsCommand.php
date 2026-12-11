<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Sync\AccountDirectoryService;
use Illuminate\Console\Command;

final class RefreshAccountsCommand extends Command
{
    protected $signature = 'accounts:refresh';

    protected $description = 'Refresh connected accounts from fansapi: names, authentication and scope';

    public function handle(AccountDirectoryService $directory): int
    {
        $count = $directory->refresh();
        $this->info("Refreshed {$count} accounts.");

        return self::SUCCESS;
    }
}
