<?php

namespace App\Domain\Ai\Internal\Viewing;

use Illuminate\Support\Facades\Config;

/**
 * Tajemství pryč ze záznamu volání, než ho někdo uvidí (eval report, `model:calls`). Kanonický
 * záznam hlavičky ani klíče nenese; může je ale zopakovat text, který do záznamu přišel zvenku
 * (chyba poskytovatele, výjimka transportu).
 *
 * Skryje hodnotu každého klíče z `config/ai.php`, jehož jméno končí na `key`, `token`, `secret`
 * nebo `password` (klíč nového poskytovatele tak pokryje sám), a hodnotu hlavičky
 * `Authorization` ve tvaru HTTP (`Authorization: Bearer …`). Hlavičky jednotlivých
 * poskytovatelů nese jen jejich transport; jejich hodnotou je klíč z konfigurace.
 */
final class Secrets
{
    public const string MASK = '[skryto]';

    /** Kratší hodnota není klíč (a skrýt ji všude by poškodilo text). */
    private const int MIN_LENGTH = 8;

    private const string SECRET_NAME = '/(^|_)(key|token|secret|password)$/i';

    private const string AUTHORIZATION = '/\b((?:proxy-)?authorization["\']?\s*[:=]\s*["\']?)(?:(bearer|basic)\s+)?[^\s"\',;]+/i';

    /**
     * @template TKey of array-key
     *
     * @param  array<TKey, mixed>  $value
     * @return array<TKey, mixed>
     */
    public static function redact(array $value): array
    {
        $secrets = self::configured(Config::array('ai'));
        array_walk_recursive($value, function (mixed &$item) use ($secrets): void {
            if (is_string($item)) {
                $item = self::text($item, $secrets);
            }
        });

        return $value;
    }

    /**
     * @param  list<string>  $secrets
     */
    private static function text(string $text, array $secrets): string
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
