<?php

use App\Http\Controllers\HealthController;
use App\Http\Controllers\OverviewController;
use App\Http\Controllers\ReceiptController;
use App\Http\Controllers\ReportController;
use App\Livewire\Register;
use Illuminate\Support\Facades\Route;

Route::get('/', OverviewController::class)->name('overview');
Route::get('/accounts/{guid}', Register::class)->where('guid', '[0-9a-f]{32}')->name('accounts.show');
Route::get('/receipts', [ReceiptController::class, 'show'])->name('receipts.show');

Route::get('/health', HealthController::class)->name('health');
Route::get('/reports/trial-balance', [ReportController::class, 'trialBalance'])->name('reports.trial-balance');
Route::get('/reports/income-statement', [ReportController::class, 'incomeStatement'])->name('reports.income-statement');
Route::get('/reports/balance-sheet', [ReportController::class, 'balanceSheet'])->name('reports.balance-sheet');
