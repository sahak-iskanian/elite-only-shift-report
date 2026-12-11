<?php

declare(strict_types=1);

namespace App\Services\Sync;

use App\FansApi\Exceptions\FansApiException;
use App\FansApi\FansApi;
use App\Repositories\AccountRepository;

/** Mirrors fansapi's account list once a day (KTD8): names, authentication and scope. */
final class AccountDirectoryService
{
    public function __construct(
        private readonly FansApi $api,
        private readonly AccountRepository $accounts,
    ) {}

    /** @return int accounts returned by the API */
    public function refresh(): int
    {
        $remote = $this->api->accounts();

        // An empty answer is far more likely a glitch than every model leaving; never empty the scope on it.
        if ($remote === []) {
            throw new FansApiException('fansapi returned no accounts; keeping the current list');
        }

        $this->accounts->syncDirectory($remote, array_values(array_map('strval', (array) config('fansapi.accounts'))));

        return count($remote);
    }
}
