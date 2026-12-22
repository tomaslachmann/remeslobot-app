<?php

namespace App\Domain\Users\SignIn;

use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;

/**
 * Přihlášení neprošlo ({@see Rejection}). `reasonCode` je stálý strojový kód pro aplikaci,
 * `retryAfter` počet sekund do dalšího možného pokusu (u uzamčení a příliš častého kódu).
 */
final class SignInRejected extends Rejection
{
    /** Kódy, podle kterých aplikace jedná; kontrakt je vypíše ve výčtu `RejectionCode` (#1979). */
    public const string CONSENTS_REQUIRED = 'consents_required';

    public const string CONSENTS_OUTDATED = 'consents_outdated';

    public const string DEVICE_TAKEN = 'device_taken';

    public const string INVALID_EMAIL = 'invalid_email';

    public const string EMAIL_UNVERIFIED = 'email_unverified';

    private function __construct(string $reasonCode, string $reason, public readonly ?int $retryAfter = null)
    {
        parent::__construct($reasonCode, $reason, $retryAfter === null ? [] : ['retry_after' => $retryAfter]);
    }

    public static function invalidCredentials(): self
    {
        return new self('invalid_credentials', 'Přihlašovací údaje chybí nebo nemají správný tvar.');
    }

    public static function invalidPhone(): self
    {
        return new self('invalid_phone', 'Neplatné telefonní číslo.');
    }

    public static function unsupportedPhone(): self
    {
        return new self('unsupported_phone', 'Na toto číslo kód neposíláme; zadej mobilní číslo.');
    }

    public static function dailyLimit(int $retryAfter): self
    {
        return new self('daily_limit', 'Na toto číslo dnes už další kód nepošleme.', $retryAfter);
    }

    /** Denní strop kódů na jeden e-mail (#210); kód `daily_limit` je stejný jako u telefonu. */
    public static function emailDailyLimit(int $retryAfter): self
    {
        return new self('daily_limit', 'Na tento e-mail dnes už další kód nepošleme.', $retryAfter);
    }

    /** Kód jistě neodešel (#210); nový jde poslat hned. */
    public static function codeNotSent(): self
    {
        return new self('code_not_sent', 'Kód se nepodařilo poslat. Zkus to znovu.');
    }

    public static function rateLimited(int $retryAfter): self
    {
        return new self('rate_limited', 'Příliš mnoho požadavků, zkus to později.', $retryAfter);
    }

    public static function invalidNonce(): self
    {
        return new self('invalid_nonce', 'Přihlášení vypršelo nebo už bylo použité, zkus to znovu.');
    }

    /**
     * Neúspěch akce v přihlášení se stálým kódem z jejího odmítnutí; konflikt verze odmítnutí
     * není ({@see Result::rejectionCode()}).
     */
    public static function fromResult(Result $result): self
    {
        return new self($result->rejectionCode($result->outcome->value), $result->reason ?? 'Přihlášení se nepodařilo dokončit.');
    }

    public static function invalidCode(): self
    {
        return new self('invalid_code', 'Kód nesouhlasí nebo vypršel.');
    }

    public static function locked(int $retryAfter): self
    {
        return new self('locked', 'Příliš mnoho špatných pokusů, zkus to později.', $retryAfter);
    }

    public static function tooSoon(int $retryAfter): self
    {
        return new self('too_soon', 'Nový kód půjde poslat za chvíli.', $retryAfter);
    }

    public static function consentsRequired(): self
    {
        return new self(self::CONSENTS_REQUIRED, 'K registraci jsou potřeba všechny povinné souhlasy.');
    }

    /**
     * Souhlas nebo texty obrazovky registrace mají jinou verzi či otisk než aktuální znění.
     * Moje rozhodnutí (implementace): vlastní kód, aby aplikace věděla, že má znění načíst
     * znovu (`GET /legal-documents`, #179) a ukázat ho uživateli, ne jen chybějící políčko.
     * Nové znění aplikace načte sama a vymaže zaškrtnutí, proto text nežádá „načti“, jen
     * „přečti a potvrď“.
     */
    public static function consentsOutdated(): self
    {
        return new self(self::CONSENTS_OUTDATED, 'Znění souhlasů se změnilo. Přečti si nové znění a potvrď ho znovu.');
    }

    /** Registrace bez rodu (#1062): rod říká člověk v registraci, ze jména se neodvozuje. */
    public static function genderRequired(): self
    {
        return new self('gender_required', 'K registraci je potřeba vybrat, jestli jsi pan, nebo paní.');
    }

    /** Registrace telefonem bez e-mailu (#210). */
    public static function emailRequired(): self
    {
        return new self('email_required', 'K registraci je potřeba e-mail.');
    }

    /** E-mail nového uživatele nemá platný tvar (#210); aplikace chybu ukáže u pole. */
    public static function invalidEmail(): self
    {
        return new self(self::INVALID_EMAIL, 'Tohle není platná e-mailová adresa.');
    }

    /** Registrace bez platného dokladu o ověření e-mailu (#210); aplikace pošle kód k ověření. */
    public static function emailUnverified(): self
    {
        return new self(self::EMAIL_UNVERIFIED, 'Ověř nejdřív e-mail.');
    }

    public static function invalidIdentityToken(): self
    {
        return new self('invalid_identity_token', 'Přihlášení přes poskytovatele se nepodařilo ověřit.');
    }

    public static function identityTaken(): self
    {
        return new self('identity_taken', 'Tento identifikátor už patří jinému uživateli.');
    }

    public static function identityPresent(): self
    {
        return new self('identity_present', 'Uživatel už identitu tohoto druhu má.');
    }

    public static function deviceTaken(): self
    {
        return new self(self::DEVICE_TAKEN, 'Zařízení patří jinému uživateli.');
    }

    public static function invalidDevice(): self
    {
        return new self('invalid_device', 'Neplatné zařízení.');
    }
}
