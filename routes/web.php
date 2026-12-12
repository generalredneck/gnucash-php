<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\ImportController;
use App\Http\Controllers\OverviewController;
use App\Http\Controllers\ReceiptController;
use App\Http\Controllers\ReceiptUploadController;
use App\Http\Controllers\ReportController;
use App\Livewire\AccountManager;
use App\Livewire\ImportWizard;
use App\Livewire\Reconcile;
use App\Livewire\Register;
use Illuminate\Support\Facades\Route;

Route::get('/login', [AuthController::class, 'show'])->name('login');
Route::post('/login', [AuthController::class, 'attempt'])->name('login.attempt');
Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

Route::get('/', OverviewController::class)->name('overview');
Route::get('/accounts/manage', AccountManager::class)->name('accounts.manage');
Route::get('/accounts/{guid}', Register::class)->where('guid', '[0-9a-f]{32}')->name('accounts.show');
Route::get('/accounts/{guid}/reconcile', Reconcile::class)->where('guid', '[0-9a-f]{32}')->name('reconcile');
Route::get('/receipts', [ReceiptController::class, 'show'])->name('receipts.show');

Route::get('/health', HealthController::class)->name('health');
Route::get('/reports/trial-balance', [ReportController::class, 'trialBalance'])->name('reports.trial-balance');
Route::get('/reports/income-statement', [ReportController::class, 'incomeStatement'])->name('reports.income-statement');
Route::get('/reports/balance-sheet', [ReportController::class, 'balanceSheet'])->name('reports.balance-sheet');

Route::post('/transactions/{tx}/receipt', [ReceiptUploadController::class, 'store'])->where('tx', '[0-9a-f]{32}')->name('receipts.store');
Route::delete('/transactions/{tx}/receipt', [ReceiptUploadController::class, 'destroy'])->where('tx', '[0-9a-f]{32}')->name('receipts.destroy');

Route::get('/import', [ImportController::class, 'index'])->name('import');
Route::post('/import/file', [ImportController::class, 'upload'])->name('import.upload');
Route::post('/import/presets', [ImportController::class, 'importPresets'])->name('import.presets');
Route::post('/import/presets/delete', [ImportController::class, 'deletePreset'])->name('import.presets.delete');
Route::get('/import/{token}', ImportWizard::class)->where('token', '[0-9a-f]{32}')->name('import.show');
