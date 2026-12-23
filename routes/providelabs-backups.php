<?php

use App\Http\Controllers\Admin\DatabaseBackupController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'throttle:60,1'])
    ->prefix('admin/backups')->name('admin.backups.')
    ->group(function () {
        Route::get('/', [DatabaseBackupController::class, 'index'])->name('index');
        Route::post('/', [DatabaseBackupController::class, 'store'])->middleware('throttle:3,1')->name('store');
        Route::post('/{backup}/download', [DatabaseBackupController::class, 'download'])->whereUuid('backup')->middleware('throttle:6,1')->name('download');
        Route::delete('/{backup}', [DatabaseBackupController::class, 'destroy'])->whereUuid('backup')->middleware('throttle:6,1')->name('destroy');
    });
