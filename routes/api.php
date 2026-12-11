<?php

declare(strict_types=1);

use App\Http\Controllers\ShiftReportController;
use Illuminate\Support\Facades\Route;

Route::get('/report', ShiftReportController::class)->middleware('throttle:60,1')->name('report');
