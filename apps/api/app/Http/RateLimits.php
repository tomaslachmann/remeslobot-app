<?php

namespace App\Http;

use App\Domain\Users\SignIn\SignInRejected;
use App\Domain\Users\SignInSettings;
use App\Http\Controllers\Storefront\StorefrontController;
use App\Http\Responses\SignInError;
use App\Http\Routing\RouteMiddleware;
use App\Http\Storefront\StorefrontLiveAccess;
use App\Support\Codes\DailyCap;
use App\Support\Network\ClientAddress;
use Closure;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Limity požadavků přihlášení (#13) a dotazů do registru firem (#74). Adresa klienta je IPv4,
 * nebo IPv6 síť /64 ({@see ClientAddress}). Globální denní strop kódů není limit trasy: počítá odeslání
 * kódu pro přihlášení ({@see DailyCap}). Odpověď 429 má tvar odmítnutí přihlášení
 * (`rate_limited`, `retry_after`).
 *
 * Registr firem: jeden uživatel nesmí vyčerpat limit ARES pro celý server (MF omezuje provoz
 * nad 500 dotazů za minutu z jedné adresy). Odpověď 429 má stejný tvar jako u přihlášení.
 *
 * Živá výloha (#24): stejný limit jako u přihlášení chrání PHP před dotazováním, to je ale jen
 * pojistka; hlavní stropy drží gateway (`apps/gateway/src/storefront/limits.ts`).
 *
 * Odeslání zprávy na výloze (#751): každá nová cookie je nový zákazník a tah Báry, hlavní brzdou
 * je proto adresa. Formulář čte člověk, odpověď 429 je stránka výlohy, ne odmítnutí přihlášení.
 *
 * Webhooky Vonage (#241) a události SES přes SNS (#1594): veřejná adresa, limit podle adresy před ověřením podpisu;
 * odmítnutí jde do logu.
 *
 * Portál zákazníka (#34): otevření odkazu podle adresy. Krok z portálu (#35, dotaz #274) navíc podle odkazu a za hodinu
 * podle adresy jako zpráva z výlohy: dotaz je zpráva přes karanténu a tah Báry na účet firmy.
 */
final class RateLimits
{
    public const string SIGN_IN_CODE = 'sign-in-code';

    /** Kód k ověření e-mailu (#210): stejná výše jako u SMS, vlastní počítadlo, ať e-mail neubírá kódy z SMS. */
    public const string EMAIL_CODE = 'email-code';

    public const string SIGN_IN = 'sign-in';

    public const string BUSINESS_REGISTER = 'business-register';

    public const string STOREFRONT_LIVE = 'storefront-live';

    public const string STOREFRONT_SEND = 'storefront-send';

    public const string PORTAL = 'portal';

    public const string PORTAL_STEP = 'portal-step';

    public const string VONAGE_WEBHOOK = 'vonage-webhook';

    public const string SES_WEBHOOK = 'ses-webhook';

    public const string PAYMENT_WEBHOOK = 'payment-webhook';

    /** Dotazů do registru za minutu na uživatele; seznámení jich potřebuje jednotky. */
    private const int BUSINESS_REGISTER_PER_MINUTE = 20;

    /** Dotazů živé výlohy na relaci: 3 karty × 80 dotazů za minutu (750 ms během tahu). */
    private const int STOREFRONT_LIVE_PER_SESSION_PER_MINUTE = 240;

    /** Dotazů bez platné relace: gateway i kdokoli napřímo; nic z toho nemá vracet data. */
    private const int STOREFRONT_LIVE_ANONYMOUS_PER_MINUTE = 30;

    /** Zpráv za minutu z jedné relace; odhad pro pilot, žádné měření za ním není. Člověk napíše pár zpráv. */
    private const int STOREFRONT_SEND_PER_SESSION_PER_MINUTE = 10;

    /** Zpráv za minutu z jedné adresy: firma nebo rodina za jednou veřejnou adresou. Odhad jako výše. */
    private const int STOREFRONT_SEND_PER_ADDRESS_PER_MINUTE = 20;

    /** Zpráv za hodinu z jedné adresy: horní mez pro skript, který si každou minutu počká. Odhad jako výše. */
    private const int STOREFRONT_SEND_PER_ADDRESS_PER_HOUR = 60;

    /** Otevření portálu za minutu z jedné adresy. Token uhodnout nejde (256 bitů), limit šetří databázi. Odhad pro pilot. */
    private const int PORTAL_PER_ADDRESS_PER_MINUTE = 60;

    /** Kroků za minutu z jednoho odkazu (otisk tokenu); jako zprávy z jedné relace výlohy. Odhad pro pilot. */
    private const int PORTAL_STEP_PER_LINK_PER_MINUTE = 10;

    /**
     * Kroků za hodinu z jedné adresy; jako zprávy výlohy z jedné adresy. Odhad pro pilot.
     * TODO(#119): jako u výlohy ({@see self::storefrontSend()}) je adresa zatím adresa socketu; za proxy by se o limit
     * dělil celý server, včetně potvrzení termínů (#35). Důvěryhodná proxy se musí nastavit dřív, než portál půjde ven.
     */
    private const int PORTAL_STEP_PER_ADDRESS_PER_HOUR = 60;

    /**
     * Webhooků Vonage za minutu z jedné adresy (#241): veřejná adresa, limit běží před ověřením podpisu.
     * Vonage posílá z malého počtu adres, proto limit vysoký; odhad pro pilot, žádné měření za ním není.
     * Při 429 Vonage webhook zopakuje. TODO(#119): za proxy by se o limit dělil celý server.
     */
    private const int VONAGE_WEBHOOK_PER_ADDRESS_PER_MINUTE = 600;

    /**
     * Zpráv SNS za minutu z jedné adresy (#1594): stejný odhad jako u Vonage, SNS posílá z adres AWS a při 429
     * zprávu zopakuje podle zásady doručení tématu. TODO(#119): za proxy by se o limit dělil celý server.
     */
    private const int SES_WEBHOOK_PER_ADDRESS_PER_MINUTE = 600;

    /**
     * Webhooků poskytovatele plateb za minutu z jedné adresy (#319): stejný odhad jako u Vonage, limit běží před
     * ověřením podpisu a při 429 poskytovatel webhook zopakuje. TODO(#119): za proxy by se o limit dělil celý server.
     */
    private const int PAYMENT_WEBHOOK_PER_ADDRESS_PER_MINUTE = 600;

    public static function register(): void
    {
        foreach (self::limiters() as $name => $limiter) {
            RateLimiter::for($name, $limiter);
        }
    }

    /**
     * Hlídá routu limiter odsud? Na API trasách má jeho 429 tvar odmítnutí (`TooManyRequests` v kontraktu).
     * Middleware v jakémkoli tvaru: `throttle:{jméno}`, `ThrottleRequests::using(…)` i ve skupině.
     */
    public static function guards(Route $route): bool
    {
        return collect(RouteMiddleware::of($route))->contains(
            fn (array $middleware): bool => is_a($middleware['class'], ThrottleRequests::class, true)
                && array_key_exists(explode(',', $middleware['parameters'])[0], self::limiters()),
        );
    }

    /** @return array<string, Closure(Request): (Limit|list<Limit>)> */
    private static function limiters(): array
    {
        return [
            // Globální denní strop kódů hlídá odeslání (`DailyCap`).
            self::SIGN_IN_CODE => self::codes(...),
            self::EMAIL_CODE => self::codes(...),
            self::SIGN_IN => fn (Request $request) => self::respond(
                Limit::perMinute(SignInSettings::positive('limits.attempts_per_ip_per_minute'))->by('ip:'.ClientAddress::key($request->ip())),
            ),
            // Throttle běží před ověřením tokenu, proto klíčem je otisk tokenu, ne ID uživatele.
            self::BUSINESS_REGISTER => fn (Request $request) => self::respond(
                Limit::perMinute(self::BUSINESS_REGISTER_PER_MINUTE)->by('business-register:'.hash('sha256', (string) $request->bearerToken())),
            ),
            self::STOREFRONT_LIVE => fn (Request $request) => self::respond(self::storefrontLive($request)),
            self::STOREFRONT_SEND => fn (Request $request) => array_map(self::respondWithStorefrontPage(...), self::storefrontSend($request)),
            // Odpověď 429 je obecná stránka chyby: portál čte člověk a o odkazu nic neprozradí.
            self::PORTAL => fn (Request $request) => Limit::perMinute(self::PORTAL_PER_ADDRESS_PER_MINUTE)->by('portal:address:'.ClientAddress::key($request->ip())),
            // Hodinový limit první jako u výlohy ({@see self::storefrontSend()}).
            self::PORTAL_STEP => fn (Request $request) => [
                Limit::perHour(self::PORTAL_STEP_PER_ADDRESS_PER_HOUR)->by('portal-step:address:hour:'.ClientAddress::key($request->ip())),
                Limit::perMinute(self::PORTAL_STEP_PER_LINK_PER_MINUTE)->by('portal-step:link:'.hash('sha256', (string) $request->route('token'))),
            ],
            // Každé odmítnutí webhooku je `warning` v logu, stejně jako neplatný podpis (#241).
            self::VONAGE_WEBHOOK => fn (Request $request) => self::respond(
                Limit::perMinute(self::VONAGE_WEBHOOK_PER_ADDRESS_PER_MINUTE)->by('vonage-webhook:address:'.ClientAddress::key($request->ip())),
                fn () => Log::warning('Webhook Vonage odmítnut.', ['reason' => 'rate_limited']),
            ),
            self::SES_WEBHOOK => fn (Request $request) => self::respond(
                Limit::perMinute(self::SES_WEBHOOK_PER_ADDRESS_PER_MINUTE)->by('ses-webhook:address:'.ClientAddress::key($request->ip())),
                fn () => Log::warning('Zpráva SNS odmítnuta.', ['reason' => 'rate_limited']),
            ),
            self::PAYMENT_WEBHOOK => fn (Request $request) => self::respond(
                Limit::perMinute(self::PAYMENT_WEBHOOK_PER_ADDRESS_PER_MINUTE)->by('payment-webhook:address:'.ClientAddress::key($request->ip())),
                fn () => Log::warning('Webhook plateb předplatného odmítnut.', ['reason' => 'rate_limited']),
            ),
        ];
    }

    /** Žádostí o kód z jedné adresy za hodinu; počítadlo má každý limiter své podle jména. */
    private static function codes(Request $request): Limit
    {
        return self::respond(Limit::perHour(SignInSettings::positive('limits.codes_per_ip_per_hour'))->by('ip:'.ClientAddress::key($request->ip())));
    }

    /**
     * Relace, která na výloze psala, má vlastní počítadlo (adresa je za gateway pořád stejná). Bez
     * ní se počítá podle adresy; podvržená cookie si tak nevyrobí nové počítadlo při každém dotazu.
     */
    private static function storefrontLive(Request $request): Limit
    {
        return StorefrontLiveAccess::isOpenAnywhere($request)
            ? Limit::perMinute(self::STOREFRONT_LIVE_PER_SESSION_PER_MINUTE)->by('storefront-live:session:'.StorefrontLiveAccess::sessionKey($request))
            : Limit::perMinute(self::STOREFRONT_LIVE_ANONYMOUS_PER_MINUTE)->by('storefront-live:address:'.ClientAddress::key($request->ip()));
    }

    /**
     * Klíč každého limitu musí být jiný i při stejné adrese: framework je rozlišuje jen podle klíče.
     * Hodinový limit je první, protože `Retry-After` hlásí první vyčerpaný limit v seznamu; zákazník
     * tak nedostane minutu, po které by narazil znovu.
     *
     * TODO(#119): adresa je `$request->ip()`, tedy zatím vždy adresa socketu, protože aplikace žádné
     * proxy nevěří (`trustProxies` v `bootstrap/app.php` není). Za Caddy by se všichni zákazníci
     * dělili o jedno počítadlo adresy, proxy se musí nastavit dřív, než výloha půjde ven.
     *
     * @return list<Limit>
     */
    private static function storefrontSend(Request $request): array
    {
        $address = ClientAddress::key($request->ip());

        return [
            Limit::perHour(self::STOREFRONT_SEND_PER_ADDRESS_PER_HOUR)->by('storefront-send:address:hour:'.$address),
            Limit::perMinute(self::STOREFRONT_SEND_PER_SESSION_PER_MINUTE)->by('storefront-send:session:'.StorefrontLiveAccess::sessionKey($request)),
            Limit::perMinute(self::STOREFRONT_SEND_PER_ADDRESS_PER_MINUTE)->by('storefront-send:address:minute:'.$address),
        ];
    }

    private static function respondWithStorefrontPage(Limit $limit): Limit
    {
        return $limit->response(fn (Request $request, array $headers) => app(StorefrontController::class)
            ->tooManyMessages($request, (string) $request->route('slug'), self::retryAfter($headers)));
    }

    /** @param  (Closure(): void)|null  $rejected  co se stane při odmítnutí, než odejde 429 */
    private static function respond(Limit $limit, ?Closure $rejected = null): Limit
    {
        return $limit->response(function (Request $request, array $headers) use ($rejected) {
            $rejected?->__invoke();

            return SignInError::from(SignInRejected::rateLimited(self::retryAfter($headers)));
        });
    }

    /** @param  array<mixed>  $headers */
    private static function retryAfter(array $headers): int
    {
        $retryAfter = $headers['Retry-After'] ?? 60;

        return is_numeric($retryAfter) ? (int) $retryAfter : 60;
    }
}
