<?php

use App\Http\Controllers\ApplyFormController;
use App\Http\Middleware\CompressResponse;
use Illuminate\Support\Facades\Route;

// Pages this program sends itself (not the API, not the CRM website). No session and no cookies.

// The customer's application form: the page arrives with this customer's details already inside.
Route::get('/apply/{token}', [ApplyFormController::class, 'page'])
    ->where('token', '[A-Za-z0-9]+')
    ->middleware(['throttle:120,1,apply-page', CompressResponse::class]);
