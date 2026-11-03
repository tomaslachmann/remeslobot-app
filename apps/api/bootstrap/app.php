<?php

use App\Domain\Actions\Rejection;
use App\Http\Middleware\ActForCompany;
use App\Http\Middleware\ActForCompanyWithoutTransaction;
use App\Http\Middleware\AuthenticateUser;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // `user` ověří token a pustí požadavek v kontextu uživatele, `company` za ním otevře
        // kontext firmy jen aktivnímu členovi (#13).
        // `company.without_transaction` ověří totéž v krátké transakci a kontroler pustí mimo ni,
        // pro požadavky čekající na síť (ARES, #74).
        $middleware->alias([
            'user' => AuthenticateUser::class,
            'company' => ActForCompany::class,
            'company.without_transaction' => ActForCompanyWithoutTransaction::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(fn (Rejection $error) => response()->json(['code' => $error->reasonCode, 'message' => $error->getMessage()], 422));
        // Odmítnutí s kódem (`Rejection` a každý její potomek: neplatné IČO, obsazené ID…) klient
        // opraví; není to chyba aplikace, do logu ani monitoringu nepatří (#356). Neošetřené
        // výjimky se hlásí dál jako `error`.
        $exceptions->dontReport(Rejection::class);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
