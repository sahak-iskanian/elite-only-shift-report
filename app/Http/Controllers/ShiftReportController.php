<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Resources\ShiftReportResource;
use App\Services\Reports\ShiftReportService;

final class ShiftReportController
{
    public function __invoke(ShiftReportService $reports): ShiftReportResource
    {
        return new ShiftReportResource($reports->current());
    }
}
