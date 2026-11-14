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
        return new self('consents_required', 'K registraci jsou potřeba všechny povinné souhlasy.');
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
        return new self('consents_outdated', 'Znění souhlasů se změnilo. Přečti si nové znění a potvrď ho znovu.');
    }

    /**
     * Registrace bez rodu (#1060, zakladatel 14. 11. 2026: „Rod povinný v registraci“): bez rodu
     * se nedokončí, aplikace se na něj zeptá. Kód z SMS platí dál jako u souhlasů.
     * TODO(#1062): zatím se nepoužívá, zapne se s mobilní registrací, která rod pošle.
     */
    public static function genderRequired(): self
    {
        return new self('gender_required', 'K registraci je potřeba rod (female, male).');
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
        return new self('device_taken', 'Zařízení patří jinému uživateli.');
    }

    public static function invalidDevice(): self
    {
        return new self('invalid_device', 'Neplatné zařízení.');
    }
}
