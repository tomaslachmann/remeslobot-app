<?php

namespace App\Domain\CustomerPortal\Quotes\Steps\Accept;

use App\Domain\Company\Company;
use App\Domain\Company\Profile\PublicStorefront;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\CustomerPortal\Steps\PortalStepInput;
use App\Domain\People\Identifiers\PersonIdentifier;
use App\Domain\People\Identifiers\Phone\PhoneType;
use App\Domain\Sms\SmsDailyCap;
use App\Domain\Sms\SmsMessage;
use App\Domain\Sms\SmsSender;
use App\Domain\Users\Methods\Phone\PhoneNumbers;
use App\Domain\Users\SignIn\SignInRejected;
use App\Support\Codes\OneTimeCode;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Jednorázový kód před „Přijímám“ (ADR 0005, #274 část E). Kód jde stejně jako kód pro přihlášení jen přes port SMS
 * ({@see SmsSender}) na mobilní číslo příjemce odkazu, nikdy do místnosti ani do události, a uložený je jen jeho otisk
 * ({@see OneTimeCode}). Otisk váže kód na odkaz, odeslanou verzi nabídky a klíč formuláře přijetí, který vznikne
 * s kódem a stránka ho vykreslí ({@see self::pendingKey()}): kód jiné verze nebo jiného formuláře neplatí.
 *
 * Kód si vyžádal zákazník sám, je to odpověď na jeho krok: tiché hodiny, zeď 22–06, strop zahajovaných zpráv, okno
 * ani `contact_refused` se na něj neuplatní, jako na kód pro přihlášení (ADR 0047).
 *
 * Stropy (rozhodnutí zakladatele a orchestrátora): nový kód nejdřív po 60 s, nejvýš 5 za hodinu na odkaz, 10 za 24 hodin na
 * číslo příjemce přes všechny jeho odkazy (klíč je otisk čísla) a globální denní strop SMS s kódem ({@see SmsDailyCap}).
 *
 * Stav kódu je krátkodobý provozní záznam v cache (jako limity kroků): zápis do firemní tabulky jde jen v akci
 * a pokus o kód akce není. Klíč cache nese firmu i odkaz; stránka ho zná jen z odkazu otevřeného tokenem.
 *
 * @phpstan-type State array{revision: string, form_key: string, hash: string, expires_at: int, used: bool}
 */
final readonly class AcceptanceCode
{
    public const string MISSING = 'acceptance_code_missing';

    public const string WRONG = 'acceptance_code_wrong';

    public const string EXPIRED = 'acceptance_code_expired';

    public const string EXHAUSTED = 'acceptance_code_exhausted';

    public const string TOO_SOON = 'acceptance_code_too_soon';

    public const string LIMIT = 'acceptance_code_limit';

    public const string PHONE_LIMIT = 'acceptance_code_phone_limit';

    /** Globální denní strop SMS s kódem je vyčerpaný. */
    public const string UNAVAILABLE = 'acceptance_code_unavailable';

    /** Číslic kódu; pole kódu na stránce jich víc nepřijme. */
    public const int DIGITS = 6;

    private const int VALID_SECONDS = 600;

    private const int MAX_ATTEMPTS = 5;

    private const int RESEND_SECONDS = 60;

    private const int CODES_PER_HOUR = 5;

    private const int CODES_PER_PHONE_PER_DAY = 10;

    /** Jak dlouho cache stav drží: po platnosti ještě rozliší prošlý kód od žádného a přehraje dvojí odeslání. */
    private const int STATE_SECONDS = 3600;

    private const string PURPOSE = 'portal_acceptance';

    public function __construct(private SmsSender $sms) {}

    /**
     * Nabízí odkaz přijetí s kódem? Jen když SMS opravdu dojde ({@see SmsSender::delivers()}) a příjemce má
     * číslo, na které jde poslat SMS s kódem ({@see PhoneNumbers::assertTextable()}).
     * TODO(#244): příjemce jen s e-mailem „Přijímám“ nedostane, dokud kód nepůjde e-mailem; dotaz mu zůstává.
     */
    public function offered(PortalLink $link): bool
    {
        return $this->sms->delivers() && $this->phone($link) !== null;
    }

    /**
     * Vydá nový kód k odeslané verzi a pošle ho SMS příjemci odkazu. `null` = kód odešel, nebo jde o dvojí odeslání
     * téhož formuláře (`$requestKey`), které druhou SMS neposílá; jinak kód odmítnutí (moc brzy, některý strop).
     * Dvojí odeslání pozná atomická značka klíče formuláře zapsaná jako první, takže i souběžné; odmítnutí ji smaže.
     */
    public function issue(PortalLink $link, string $revisionId, string $requestKey): ?string
    {
        $phone = $this->phone($link);
        if ($phone === null) {
            return self::MISSING;
        }
        $request = $this->key($link, 'request:'.$requestKey);
        if (! Cache::add($request, true, self::STATE_SECONDS)) {
            return null;
        }
        $refusal = $this->limit($link, $phone);
        if ($refusal !== null) {
            Cache::forget($request);

            return $refusal;
        }
        $code = OneTimeCode::generate(self::DIGITS);
        $formKey = (string) Str::uuid7();
        Cache::put($this->key($link), [
            'revision' => strtolower($revisionId),
            'form_key' => $formKey,
            'hash' => OneTimeCode::hash(self::PURPOSE, $this->bound($link, $revisionId, PortalStepInput::actionKey($formKey), $code)),
            'expires_at' => now()->getTimestamp() + self::VALID_SECONDS,
            'used' => false,
        ], self::STATE_SECONDS);
        Cache::put($this->key($link, 'attempts:'.$formKey), 0, self::STATE_SECONDS);
        $tradesman = CompanyContext::run($link->company_id, fn (): string => PublicStorefront::of(Company::query()->findOrFail($link->company_id))->name);
        $this->sms->send(SmsMessage::code($phone, "{$tradesman}: kód pro přijetí nabídky je {$code}. Platí 10 minut."));

        return null;
    }

    /**
     * Prokázal příjemce kód formuláře přijetí? `null` = ano; jinak kód odmítnutí pro text zákazníkovi. Každý pokus
     * se počítá, po {@see self::MAX_ATTEMPTS} pokusech kód neplatí. Použitý kód ({@see self::used()}) dál platí jen pro
     * týž formulář se stejným kódem: dvojí odeslání pak přehraje výsledek akce, nové přijetí neudělá.
     */
    public function proven(PortalLink $link, PortalStepInput $input): ?string
    {
        $state = $this->state($link);
        if ($state === null || $state['revision'] !== strtolower($input->subject) || PortalStepInput::actionKey($state['form_key']) !== $input->key) {
            return self::MISSING;
        }
        $match = OneTimeCode::matches($state['hash'], self::PURPOSE, $this->bound($link, $input->subject, $input->key, $input->code ?? ''));
        if ($state['used']) {
            return $match ? null : self::MISSING;
        }
        if (now()->getTimestamp() >= $state['expires_at']) {
            return self::EXPIRED;
        }
        // Chybějící čítač (vyprázdněná cache) nové pokusy neotevře, ať `increment` chybějící klíč v daném store vytvoří, nebo ne.
        $counter = $this->key($link, 'attempts:'.$state['form_key']);
        $attempts = is_int(Cache::get($counter)) ? Cache::increment($counter) : false;
        if (! is_int($attempts) || $attempts > self::MAX_ATTEMPTS) {
            return self::EXHAUSTED;
        }
        if ($match) {
            return null;
        }

        return $attempts === self::MAX_ATTEMPTS ? self::EXHAUSTED : self::WRONG;
    }

    /** Přijetí s kódem prošlo: kód už nové přijetí neprokáže a stránka formulář s kódem nevykreslí. */
    public function used(PortalLink $link, PortalStepInput $input): void
    {
        $state = $this->state($link);
        if ($state !== null && PortalStepInput::actionKey($state['form_key']) === $input->key) {
            Cache::put($this->key($link), [...$state, 'used' => true], self::STATE_SECONDS);
        }
    }

    /** Klíč formuláře přijetí s polem kódu, když k verzi čeká kód, který ještě platí; jinak `null`. */
    public function pendingKey(PortalLink $link, string $revisionId): ?string
    {
        $state = $this->state($link);
        if ($state === null || $state['used'] || $state['revision'] !== strtolower($revisionId) || now()->getTimestamp() >= $state['expires_at']) {
            return null;
        }
        $attempts = Cache::get($this->key($link, 'attempts:'.$state['form_key']));

        return is_int($attempts) && $attempts < self::MAX_ATTEMPTS ? $state['form_key'] : null;
    }

    /** Pustí stropy kód k odeslání a započítá ho? `null` = ano; jinak kód odmítnutí a nic se nezapočítá. */
    private function limit(PortalLink $link, string $phone): ?string
    {
        $hourly = $this->key($link, 'hour');
        $daily = 'portal-acceptance-code:phone:'.OneTimeCode::hash(self::PURPOSE.'_phone', $phone);
        if (RateLimiter::tooManyAttempts($hourly, self::CODES_PER_HOUR)) {
            return self::LIMIT;
        }
        if (RateLimiter::tooManyAttempts($daily, self::CODES_PER_PHONE_PER_DAY)) {
            return self::PHONE_LIMIT;
        }
        $resend = $this->key($link, 'resend');
        if (! Cache::add($resend, true, self::RESEND_SECONDS)) {
            return self::TOO_SOON;
        }
        if (! SmsDailyCap::take()) {
            Cache::forget($resend);
            SmsDailyCap::alert();

            return self::UNAVAILABLE;
        }
        RateLimiter::hit($hourly, 3600);
        RateLimiter::hit($daily, 86400);

        return null;
    }

    /** @return State|null */
    private function state(PortalLink $link): ?array
    {
        $state = Cache::get($this->key($link));

        return is_array($state) && is_string($state['revision'] ?? null) && is_string($state['form_key'] ?? null)
            && is_string($state['hash'] ?? null) && is_int($state['expires_at'] ?? null)
            && is_bool($state['used'] ?? null) ? $state : null;
    }

    private function key(PortalLink $link, ?string $part = null): string
    {
        return "portal-acceptance-code:{$link->company_id}:{$link->id}".($part === null ? '' : ':'.$part);
    }

    private function bound(PortalLink $link, string $revisionId, string $actionKey, string $code): string
    {
        return "{$link->id}:".strtolower($revisionId).":{$actionKey}:{$code}";
    }

    /** Nejstarší číslo příjemce, na které jde poslat SMS s kódem; jako SMS kanál bere nejstarší kontakt. */
    private function phone(PortalLink $link): ?string
    {
        $phones = CompanyContext::run($link->company_id, fn (): array => PersonIdentifier::query()
            ->where('person_id', $link->person_id)->where('type', PhoneType::NAME)
            ->orderBy('created_at')->pluck('value_normalized')->all());
        foreach ($phones as $phone) {
            if (is_string($phone) && self::textable($phone)) {
                return $phone;
            }
        }

        return null;
    }

    private static function textable(string $phone): bool
    {
        try {
            PhoneNumbers::assertTextable($phone);

            return true;
        } catch (SignInRejected) {
            return false;
        }
    }
}
