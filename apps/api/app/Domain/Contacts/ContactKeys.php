<?php

namespace App\Domain\Contacts;

use App\Support\Tenancy\CompanyContext;
use LogicException;

/** HMAC-SHA256: klíč je binární, v kontraktu se předává jako 64 malých hex znaků. */
final class ContactKeys
{
    /** Tvar hashe kontaktu (strukturovaný identifikátor, ADR 0041): akce, kontrolér i CHECK migrace. */
    public const string HASH = '^[a-f0-9]{64}$';

    private const string HASH_REGEX = '/'.self::HASH.'/D';

    /** Totéž jako validační pravidlo Laravelu. */
    public const string HASH_RULE = 'regex:'.self::HASH_REGEX;

    public static function isHash(mixed $hash): bool
    {
        return is_string($hash) && preg_match(self::HASH_REGEX, $hash) === 1;
    }

    /** Jen pro serverové porovnání a výmaz, nikdy pro vrácení cizího klíče přes HTTP. */
    public function forUser(string $userId): string
    {
        $secret = config('contacts.master_secret');
        if (! is_string($secret) || strlen($secret) < 32) {
            throw new LogicException('CONTACTS_MASTER_SECRET musí obsahovat alespoň 32 náhodných bajtů.');
        }

        // Oddělený účel a jednoznačně oddělená UUID. Hlavní tajemství server neopustí.
        // TODO(#236): rotace a verze klíčů nejsou v rozsahu pilotu.
        return hash_hmac('sha256', 'remeslobot:contacts:v1:'.CompanyContext::active().':'.strtolower($userId), $secret, true);
    }

    /**
     * Hash čísla klíčem člena, stejně jako ho spočítá telefon. Jediný serverový výpočet:
     * výmaz i rozlišení musí počítat stejně, jinak výmaz potichu mine.
     *
     * @param  string  $e164  číslo normalizované registrem `IdentifierTypes`
     */
    public function hash(string $userId, string $e164): string
    {
        return hash_hmac('sha256', $e164, $this->forUser($userId));
    }
}
