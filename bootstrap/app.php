<?php

use App\Http\Controllers\StorageImageController;
use App\Http\Controllers\WebManifestController;
use App\Http\Middleware\EnsurePasswordIsChanged;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\SecurityHeaders;
use App\Support\ExpiredFormRedirect;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: [__DIR__.'/../routes/admin.php', __DIR__.'/../routes/web.php'],
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // Di luar grup "web": gambar tidak perlu sesi/cookie.
        then: function () {
            // Manifest PWA: tanpa sesi/cookie, dan bisa diambil browser sebelum login.
            Route::get('manifest.webmanifest', [WebManifestController::class, 'portal'])->name('manifest.portal');
            Route::get('admin/manifest.webmanifest', [WebManifestController::class, 'staff'])->name('manifest.staff');

            Route::get('storage/images/{path}', StorageImageController::class)
                ->where('path', '(?:[A-Za-z0-9_-]+/)?[A-Za-z0-9_-]+\.(?:jpe?g|png|webp|gif)')
                ->name('storage.image');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(SecurityHeaders::class);
        $middleware->alias(['active' => EnsureUserIsActive::class, 'password.changed' => EnsurePasswordIsChanged::class]);
        $middleware->redirectGuestsTo(fn () => route('login'));
        $middleware->redirectUsersTo(fn () => route('admin.dashboard'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // 419 (token CSRF kedaluwarsa): kembali ke form dengan pesan, bukan halaman error.
        $exceptions->render(new ExpiredFormRedirect);
    })->create();
