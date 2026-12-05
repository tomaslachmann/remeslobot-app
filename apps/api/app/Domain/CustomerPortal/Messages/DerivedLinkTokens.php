<?php

namespace App\Domain\CustomerPortal\Messages;

use App\Domain\CustomerPortal\PortalLinks;
use LogicException;

/**
 * Tokeny odkazů do portálu ve zprávách (#277, dodatek ADR 0047): HMAC-SHA256 ID odkazu klíčem odkazů, base64url,
 * 32 bajtů jako náhodný token. Server drží jen otisk tokenu z doby vydání, takže adresu odkazu složí jen klíč, který
 * platil při vydání: proto se zkouší i předchozí klíče ({@see self::of()}) a modul odkazu ověří otisk proti uloženému
 * ({@see PortalLinks::messageUrl()}).
 *
 * Klíč je `PORTAL_LINK_KEY` (předchozí v `PORTAL_LINK_PREVIOUS_KEYS`). Ve výrobě je povinný ({@see self::assertConfigured()});
 * mimo ni se bez něj odvodí z `APP_KEY` a jeho předchozích klíčů přes HKDF s pevným kontextem, takže jiné použití
 * `APP_KEY` token nesloží.
 *
 * Při úniku klíče se odkazy vydané pro zprávy musí hromadně odvolat a klíč vyměnit; nástroj na to zatím není.
 * TODO(#119): hromadné odvolání odkazů do portálu ve zprávách patří k provozu serveru.
 */
final class DerivedLinkTokens
{
    private const int MIN_KEY_BYTES = 32;

    /** Token odkazu `$linkId` aktuálním klíčem: ten se otiskne při vydání. */
    public static function current(string $linkId): string
    {
        return self::token(self::keys()[0], $linkId);
    }

    /**
     * Tokeny odkazu `$linkId` všemi platnými klíči, aktuální první: odkaz vydaný před výměnou klíče má otisk z předchozího.
     *
     * @return non-empty-list<string>
     */
    public static function of(string $linkId): array
    {
        return array_map(fn (string $key): string => self::token($key, $linkId), self::keys());
    }

    /**
     * Kontrola při startu ve výrobě: vlastní klíč odkazů je povinný, vazba na `APP_KEY` je jen pro vývoj.
     *
     * @throws LogicException
     */
    public static function assertConfigured(): void
    {
        self::keys(production: true);
    }

    private static function token(string $key, string $linkId): string
    {
        return rtrim(strtr(base64_encode(hash_hmac('sha256', 'remeslobot:portal-link:v1:'.strtolower($linkId), $key, true)), '+/', '-_'), '=');
    }

    /**
     * @return non-empty-list<string>
     *
     * @throws LogicException klíč chybí, ve výrobě chybí vlastní, nebo je některý kratší než 32 bajtů
     */
    private static function keys(?bool $production = null): array
    {
        $own = config('portal.link_key');
        if (is_string($own) && $own !== '') {
            return array_map(self::checked(...), [$own, ...self::list(config('portal.previous_link_keys'))]);
        }
        if ($production ?? app()->isProduction()) {
            throw new LogicException('Ve výrobě nastav vlastní PORTAL_LINK_KEY (dodatek ADR 0047).');
        }

        // Krátký nebo chybějící APP_KEY je chyba z `checked()`.
        return array_map(fn (string $appKey): string => hash_hkdf('sha256', self::checked(self::decoded($appKey)), 32, 'remeslobot:portal-link-key:v1'), [
            is_string(config('app.key')) ? config('app.key') : '',
            ...self::list(config('app.previous_keys')),
        ]);
    }

    /** @return list<string> */
    private static function list(mixed $keys): array
    {
        $keys = is_string($keys) ? explode(',', $keys) : (is_array($keys) ? $keys : []);

        return array_values(array_filter(array_map(fn (mixed $key): string => is_string($key) ? trim($key) : '', $keys), fn (string $key): bool => $key !== ''));
    }

    private static function decoded(string $appKey): string
    {
        return str_starts_with($appKey, 'base64:') ? (string) base64_decode(substr($appKey, 7), true) : $appKey;
    }

    /** @throws LogicException */
    private static function checked(string $key): string
    {
        return strlen($key) >= self::MIN_KEY_BYTES ? $key : throw new LogicException('Klíč odkazů do portálu musí mít alespoň 32 náhodných bajtů.');
    }
}
