<?php

use App\Console\Commands\IsolateSqliteQueueCommand;
use App\Console\Commands\TelegramOperationsWatchdogCommand;
use App\Console\Commands\SendTeamCelebrationsNotification;
use App\Console\Commands\TelegramOksShiftOpenCommand;
use App\Http\Middleware\EnsureUserHasRole;
use App\Http\Middleware\EnsureUserIsApproved;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: [__DIR__.'/../routes/web.php', __DIR__.'/../routes/learning.php'],
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withCommands([SendTeamCelebrationsNotification::class, IsolateSqliteQueueCommand::class, TelegramOperationsWatchdogCommand::class, TelegramOksShiftOpenCommand::class])
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [\App\Http\Middleware\UseMobileRolePreview::class, \App\Http\Middleware\RecordAcademyInteraction::class]);

        $middleware->redirectGuestsTo(fn () => route('landing'));

        $middleware->validateCsrfTokens(except: [
            'telegram/work-webhook/*',
        ]);

        $middleware->alias([
            'approved' => EnsureUserIsApproved::class,
            'role' => EnsureUserHasRole::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
