<?php

use App\Http\Controllers\Deploy\MigrateController;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Public (frontend) routes
|--------------------------------------------------------------------------
| The public site is an exact Blade transfer of hajjlife-site-html/, under the
| "frontend." name prefix. Admin routes load independently via bootstrap/app.php
| → routes/admin.php (prefix "admin", name "admin.", auth-guarded).
*/

// Deploy hook (no SSH): POST with "Authorization: Bearer <DEPLOY_TOKEN>" and a JSON body listing
// the migration files the deploy shipped ({"migrations": [...]}). Fails with 500 when a shipped
// file never reached the server or is still pending after `migrate`, so CI can't see a false
// success. Called by a script, not a browser form, so CSRF is skipped; rate-limited against
// token guessing.
Route::post('/deploy/migrate', MigrateController::class)
    ->withoutMiddleware(PreventRequestForgery::class)
    ->middleware('throttle:5,1,deploy-migrate')
    ->name('deploy.migrate');
