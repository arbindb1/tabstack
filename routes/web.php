<?php

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => Auth::check()
    ? to_route('connections.index')
    : to_route('login'))->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboard', fn () => to_route('connections.index'))->name('dashboard');
});

require __DIR__.'/settings.php';
require __DIR__.'/connections.php';
