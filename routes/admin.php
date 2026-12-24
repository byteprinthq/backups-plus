<?php

use Backups\AdminController;
use Backups\Plain;
use Illuminate\Support\Facades\Route;

// /api/admin/extensions/backups-plus, administrators only.
Route::middleware(Plain::class)->group(function (): void {
    Route::get('/', [AdminController::class, 'index']);
    Route::get('/servers', [AdminController::class, 'servers']);
    Route::patch('/servers/{uuid}', [AdminController::class, 'limits'])->whereUuid('uuid');
    Route::post('/servers/{uuid}/backup', [AdminController::class, 'backup'])->whereUuid('uuid');
    Route::delete('/gone/{uuid}', [AdminController::class, 'forget'])->whereUuid('uuid');
    Route::post('/places', [AdminController::class, 'store']);
    Route::patch('/places/{place}', [AdminController::class, 'store'])->whereNumber('place');
    Route::delete('/places/{place}', [AdminController::class, 'remove'])->whereNumber('place');
    Route::post('/places/{place}/kept', [AdminController::class, 'kept'])->whereNumber('place');
    Route::post('/places/{place}/test', [AdminController::class, 'test'])->whereNumber('place');
    Route::post('/places/{place}/check', [AdminController::class, 'check'])->whereNumber('place');
    Route::get('/trials/{trial}', [AdminController::class, 'look'])->whereAlphaNumeric('trial');
    Route::post('/places/{place}/found', [AdminController::class, 'found'])->whereNumber('place');
    Route::post('/places/{place}/hand', [AdminController::class, 'hand'])->whereNumber('place');
    Route::put('/order', [AdminController::class, 'order']);
    Route::put('/games', [AdminController::class, 'games']);
});
