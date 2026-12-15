<?php

declare(strict_types=1);

namespace App\Enums;

enum SyncKind: string
{
    /** Whole report window; runs until the account's first walk completes. */
    case Backfill = 'backfill';
    /** From the watermark minus the overlap. */
    case Incremental = 'incremental';
    /** Whole report window again, after refunds or disputes changed. */
    case Reconcile = 'reconcile';
    /** The free change-detection cycle across all accounts. */
    case Detect = 'detect';
    /** The hourly free check of stored totals against fansapi, which queues re-reads (sales:repair). */
    case Verify = 'verify';
}
