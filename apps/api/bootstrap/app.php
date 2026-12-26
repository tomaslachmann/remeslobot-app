<?php

use App\Domain\Actions\Rejection;
use App\Http\Controllers\Voice\SpeechSpendController;
use App\Http\Middleware\ActForCompany;
use App\Http\Middleware\ActForCompanyWithoutTransaction;
use App\Http\Middleware\AuthenticateUser;
use App\Http\Middleware\Input\RequireValidUtf8;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Middleware\StartStorefrontSession;
use App\Http\Middleware\TrackHttpRequest;
use App\Http\Middleware\Webhooks\VerifyVonageSignature;
use App\Http\Requests\Rooms\WriteRoomMessageRequest;
use App\Http\Responses\GenericErrorMessages;
use App\Http\Responses\IdempotencyKeyReused;
use App\Http\Responses\PostTooLarge;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::post('/internal/speech-spend', SpeechSpendController::class);
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(replace: [StartSession::class => StartStorefrontSession::class]);
        // Neplatné UTF-8 ve vstupu API odmítne hranice dřív, než ho cokoli čte (#920).
        $middleware->api(prepend: [RequireValidUtf8::class]);
        // Na začátku řetězu, ať pokryje výjimky ze všech middlewarů i kontroleru (#356).
        $middleware->prepend(TrackHttpRequest::class);
        // `user` ověří token a pustí požadavek v kontextu uživatele, `company` za ním otevře
        // kontext firmy jen aktivnímu členovi (#13).
        // `company.without_transaction` ověří totéž v krátké transakci a kontroler pustí mimo ni,
        // pro požadavky čekající na síť (ARES, #74).
        // `idempotent` ověří idempotenční klíč požadavku z telefonu u zápisových endpointů (#170).
        $middleware->alias([
            'user' => AuthenticateUser::class,
            'company' => ActForCompany::class,
            'company.without_transaction' => ActForCompanyWithoutTransaction::class,
            'idempotent' => RequireIdempotencyKey::class,
            // `vonage.signed` pustí webhook Vonage jen s platným podpisem (#1033).
            'vonage.signed' => VerifyVonageSignature::class,
        ]);
        // Text, který řemeslník píše zákazníkovi sám, odejde beze změny, ani o mezeru jinak (#180).
        $middleware->trimStrings(except: [WriteRoomMessageRequest::verbatim(...)]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Klíč požadavku jiného příkazu je během požadavku odmítnutí 422, ne 500 (#170).
        IdempotencyKeyReused::register($exceptions);
        // Požadavek nad `post_max_size` je 413 s kódem `file_too_large` (#504).
        PostTooLarge::register($exceptions);
        $exceptions->render(fn (Rejection $error) => response()->json(['code' => $error->reasonCode, 'message' => $error->forPerson()], 422));
        // Odmítnutí s kódem (`Rejection` a každý její potomek: neplatné IČO, obsazené ID…), které
        // se vykreslí jako 422, klient opraví; není to chyba aplikace, do logu ani monitoringu
        // nepatří (#356). Jen během HTTP požadavku: ve frontě a v příkazech `Rejection` nese
        // selhání systému, které nikdo neopraví (antivirová kontrola, `files:recover`), a hlásí
        // se dál jako `error` stejně jako neošetřené výjimky.
        $exceptions->dontReportWhen(fn (Throwable $error) => $error instanceof Rejection && app(TrackHttpRequest::class)->handling());
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        // 400, 401, 404, 405, 500 a 503 z frameworku s obecným českým textem, detail jen v logu (#365, #371, #920).
        GenericErrorMessages::register($exceptions);
    })
    ->withSingletons([TrackHttpRequest::class])
    ->create();
