<?php

namespace App\Domain\Ai\Calls;

use Illuminate\Support\Facades\Config;

/**
 * Tajemství pryč z textu, než ho někdo uvidí nebo než se uloží: záznam volání (sloupec `error`,
 * eval report, `model:calls`) i report eval sady s konzolí a souhrnem. Kanonický záznam hlavičky
 * ani klíče nenese; může je ale zopakovat text, který přišel zvenku (chyba poskytovatele,
 * výjimka transportu).
 *
 * Skryje hodnotu každého klíče z `config/ai.php`, jehož jméno končí na `key`, `token`, `secret`
 * nebo `password` (klíč nového poskytovatele tak pokryje sám), a hodnotu hlavičky
 * `Authorization` ve tvaru HTTP (`Authorization: Bearer …`) i ve výpisu hlaviček jako pole
 * (`"Authorization": ["Bearer …"]`). Hlavičky jednotlivých poskytovatelů nese jen jejich
 * transport; jejich hodnotou je klíč z konfigurace. Opakovaná redakce text už nemění.
 */
final class Secrets
{
    public const string MASK = '[skryto]';

    /** Kratší hodnota není klíč (a skrýt ji všude by poškodilo text). */
    private const int MIN_LENGTH = 8;

    private const string SECRET_NAME = '/(^|_)(key|token|secret|password)$/i';

    /**
     * Jméno hlavičky, oddělovač (`:`, `=`, `=>`), u pole `[` s uvozovkou, volitelné schéma a hodnota.
     * Pole jen s uvozovkou, aby maska `[skryto]` zůstala hodnotou a redakce se neopakovala.
     */
    private const string AUTHORIZATION = '/\b((?:proxy-)?authorization["\']?\s*(?:=>|[:=])\s*(?:\[\s*["\']|["\'])?)(?:(bearer|basic)\s+)?[^\s"\',;]+/i';

    /**
     * @template T of array<array-key, mixed>
     *
     * @param  T  $value
     * @return T
     */
    public static function redact(array $value): array
    {
        $secrets = self::configured(Config::array('ai'));
        array_walk_recursive($value, function (mixed &$item) use ($secrets): void {
            if (is_string($item)) {
                $item = self::mask($item, $secrets);
            }
        });

        return $value;
    }

    public static function text(string $text): string
    {
        return self::mask($text, self::configured(Config::array('ai')));
    }

    /**
     * @param  list<string>  $secrets
     */
    private static function mask(string $text, array $secrets): string
    {
        $text = str_replace($secrets, self::MASK, $text);

        return (string) preg_replace_callback(
            self::AUTHORIZATION,
            fn (array $match) => $match[1].(($match[2] ?? '') === '' ? '' : $match[2].' ').self::MASK,
            $text,
        );
    }

    /**
     * @param  array<array-key, mixed>  $config
     * @return list<string>
     */
    private static function configured(array $config): array
    {
        $secrets = [];

        foreach ($config as $name => $value) {
            if (is_array($value)) {
                array_push($secrets, ...self::configured($value));
            } elseif (is_string($value) && mb_strlen($value) >= self::MIN_LENGTH && preg_match(self::SECRET_NAME, (string) $name) === 1) {
                $secrets[] = $value;
            }
        }

        return $secrets;
    }
}
