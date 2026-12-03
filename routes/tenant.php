<?php

declare(strict_types=1);

use App\Http\Controllers\BlogController;
use App\Http\Controllers\Writer\AdminDashboardController;
use App\Http\Controllers\Writer\AuthenticatedSessionController;
use App\Http\Controllers\Writer\ContactController;
use App\Http\Controllers\Writer\ContactImportController;
use App\Http\Controllers\Writer\ContactNoteController;
use App\Http\Controllers\Writer\ImpersonationController;
use App\Http\Controllers\Writer\PostController;
use App\Http\Controllers\Writer\ProfileController;
use App\Http\Controllers\Writer\SettingsController;
use App\Http\Controllers\Writer\TagController;
use App\Http\Controllers\Writer\UserController;
use App\Http\Controllers\Writer\UserDashboardController;
use App\Http\Middleware\EnsureTenantIsActive;
use App\Http\Middleware\UseWriterGuard;
use App\Support\TenantAbility;
use Illuminate\Support\Facades\Route;
use Stancl\Tenancy\Middleware\InitializeTenancyByDomain;
use Stancl\Tenancy\Middleware\PreventAccessFromCentralDomains;
use Stancl\Tenancy\Middleware\ScopeSessions;

/*
|--------------------------------------------------------------------------
| Tenant Routes
|--------------------------------------------------------------------------
|
| Here you can register the tenant routes for your application.
| These routes are loaded by the TenantRouteServiceProvider.
|
| Feel free to customize them however you want. Good luck!
|
*/

Route::middleware([
    'web',
    InitializeTenancyByDomain::class,
    PreventAccessFromCentralDomains::class,
    ScopeSessions::class,
    EnsureTenantIsActive::class,
    UseWriterGuard::class,
])->group(function () {
    Route::get('/', [BlogController::class, 'index'])->name('blog.home');

    Route::post('/impersonate', [ImpersonationController::class, 'start'])->name('writer.impersonate');
    Route::post('/impersonation/stop', [ImpersonationController::class, 'stop'])
        ->middleware('auth:writer')
        ->name('writer.impersonation.stop');

    Route::middleware('guest:writer')->group(function () {
        Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('writer.login');
        Route::post('/login', [AuthenticatedSessionController::class, 'store']);
    });

    Route::middleware('auth:writer')->group(function () {
        Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])->name('writer.logout');

        $posts = function (): void {
            Route::get('/posts', [PostController::class, 'index'])->name('posts.index');
            Route::get('/posts/create', [PostController::class, 'create'])->name('posts.create');
            Route::post('/posts', [PostController::class, 'store'])->name('posts.store');
            Route::get('/posts/{post}', [PostController::class, 'show'])->whereNumber('post')->name('posts.show');
            Route::get('/posts/{post}/edit', [PostController::class, 'edit'])->whereNumber('post')->name('posts.edit');
            Route::put('/posts/{post}', [PostController::class, 'update'])->whereNumber('post')->name('posts.update');
            Route::delete('/posts/{post}', [PostController::class, 'destroy'])->whereNumber('post')->name('posts.destroy');
        };

        $contacts = function (): void {
            Route::middleware('can:'.TenantAbility::MANAGE_CONTACTS)->group(function () {
                Route::get('/contacts', [ContactController::class, 'index'])->name('contacts.index');
                Route::get('/contacts/create', [ContactController::class, 'create'])->name('contacts.create');
                Route::post('/contacts', [ContactController::class, 'store'])->name('contacts.store');
                Route::get('/contacts/import', [ContactImportController::class, 'create'])->name('contacts.import');
                Route::post('/contacts/import', [ContactImportController::class, 'store'])->name('contacts.import.store');
                Route::get('/contacts/imports/{import}', [ContactImportController::class, 'show'])->whereNumber('import')->name('contacts.imports.show');
                Route::get('/contacts/{contact}', [ContactController::class, 'show'])->whereNumber('contact')->name('contacts.show');
                Route::get('/contacts/{contact}/edit', [ContactController::class, 'edit'])->whereNumber('contact')->name('contacts.edit');
                Route::match(['put', 'patch'], '/contacts/{contact}', [ContactController::class, 'update'])->whereNumber('contact')->name('contacts.update');
                Route::delete('/contacts/{contact}', [ContactController::class, 'destroy'])->whereNumber('contact')->name('contacts.destroy');
                Route::put('/contacts/{contact}/shares', [ContactController::class, 'updateShares'])->whereNumber('contact')->name('contacts.shares.update');
                Route::post('/contacts/{contact}/notes', [ContactNoteController::class, 'store'])->whereNumber('contact')->name('contacts.notes.store');
                Route::match(['put', 'patch'], '/contacts/{contact}/notes/{note}', [ContactNoteController::class, 'update'])->whereNumber(['contact', 'note'])->name('contacts.notes.update');
                Route::delete('/contacts/{contact}/notes/{note}', [ContactNoteController::class, 'destroy'])->whereNumber(['contact', 'note'])->name('contacts.notes.destroy');
                Route::post('/contact-tags', [TagController::class, 'store'])->name('contact-tags.store');
                Route::match(['put', 'patch'], '/contact-tags/{tag}', [TagController::class, 'update'])->whereNumber('tag')->name('contact-tags.update');
                Route::delete('/contact-tags/{tag}', [TagController::class, 'destroy'])->whereNumber('tag')->name('contact-tags.destroy');
            });
        };

        $profile = function (): void {
            Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
            Route::put('/profile', [ProfileController::class, 'update'])->name('profile.update');
        };

        Route::middleware('tenant.admin')->prefix('admin')->name('tenant.admin.')->group(function () use ($posts, $contacts, $profile) {
            Route::get('/', AdminDashboardController::class)->name('dashboard');
            Route::get('/settings', [SettingsController::class, 'edit'])->name('settings.edit');
            Route::post('/settings', [SettingsController::class, 'update'])->name('settings.update');
            $profile();
            $posts();
            $contacts();

            Route::get('/users', [UserController::class, 'index'])->name('users.index');
            Route::post('/users/{writer}/impersonate', [ImpersonationController::class, 'impersonate'])->whereNumber('writer')->name('users.impersonate');

            Route::middleware('can:'.TenantAbility::MANAGE_USERS)->group(function () {
                Route::get('/users/create', [UserController::class, 'create'])->name('users.create');
                Route::post('/users', [UserController::class, 'store'])->name('users.store');
                Route::get('/users/{writer}/edit', [UserController::class, 'edit'])->whereNumber('writer')->name('users.edit');
                Route::match(['put', 'patch'], '/users/{writer}', [UserController::class, 'update'])->whereNumber('writer')->name('users.update');
                Route::delete('/users/{writer}', [UserController::class, 'destroy'])->whereNumber('writer')->name('users.destroy');
            });
        });

        Route::middleware('tenant.user')->prefix('app')->name('tenant.app.')->group(function () use ($posts, $contacts, $profile) {
            Route::get('/', UserDashboardController::class)->name('dashboard');
            $profile();
            $posts();
            $contacts();
        });
    });

    Route::get('/posts/{slug}', [BlogController::class, 'show'])->name('blog.show');
});
