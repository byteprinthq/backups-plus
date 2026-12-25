<?php

use Backups\Plain;
use Backups\ServerController;
use Illuminate\Support\Facades\Route;

// /api/client/servers/{server}/extensions/backups-plus. Every action checks the rights itself.
Route::middleware(Plain::class)->group(function (): void {
    Route::get('/', [ServerController::class, 'index']);
    Route::post('/', [ServerController::class, 'make'])->middleware('throttle:20,10,backups-make');
    Route::post('/delete', [ServerController::class, 'destroy']);
    Route::post('/release', [ServerController::class, 'release']);
    Route::put('/plan', [ServerController::class, 'plan']);
    Route::post('/preview', [ServerController::class, 'preview']);
    Route::get('/ready', [ServerController::class, 'ready']);
    Route::get('/targets', [ServerController::class, 'targets']);
    Route::patch('/{backup}', [ServerController::class, 'update'])->whereNumber('backup');
    Route::get('/{backup}/files', [ServerController::class, 'files'])->whereNumber('backup');
    Route::get('/{backup}/compare', [ServerController::class, 'compare'])->whereNumber('backup');
    Route::post('/{backup}/restore', [ServerController::class, 'restore'])->whereNumber('backup');
    Route::post('/{backup}/pack', [ServerController::class, 'pack'])->whereNumber('backup');
    Route::post('/runs/{run}/stop', [ServerController::class, 'stop'])->whereNumber('run');
    Route::post('/runs/{run}/anyway', [ServerController::class, 'anyway'])->whereNumber('run');
    Route::get('/runs/{run}/link', [ServerController::class, 'link'])->whereNumber('run');
});
