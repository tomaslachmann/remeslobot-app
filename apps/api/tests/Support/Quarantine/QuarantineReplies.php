<?php

namespace Tests\Support\Quarantine;

use App\Domain\Ai\Reply;
use App\Domain\Quarantine\FixedQuarantine;

/**
 * Odpovědi fake modelu pro karanténu (#105): JSON podle jejího strict schématu. A příznak, který
 * nese každá zpráva z mailu, SMS a sdílení v ostatních testech ({@see FixedQuarantine} z `TestCase`).
 */
final class QuarantineReplies
{
    /**
     * Přečtená zpráva bez podezření; `$fields` přepíšou výchozí pole ({@see self::fields()}).
     *
     * @param  array<string, mixed>  $fields
     */
    public static function read(array $fields = []): Reply
    {
        return Reply::withText(json_encode([...self::fields(), ...$fields], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Výchozí pole odpovědi.
     *
     * @return array<string, mixed>
     */
    public static function fields(): array
    {
        return [
            'intent' => 'Poptávka opravy kapající baterie',
            'dates' => ['ve čtvrtek'],
            'amounts' => [],
            'addresses' => ['Lipová 12, Brno'],
            'request_summary' => 'Kape baterie v koupelně, prosí o opravu ve čtvrtek.',
            'injection_suspected' => false,
        ];
    }

    /**
     * Příznak karantény u zprávy přijaté v testu bez vlastní karantény.
     *
     * @return array{status: string, injection_suspected?: bool}
     */
    public static function fixedFlags(): array
    {
        return (new FixedQuarantine)->extract('', 'sms')->flags();
    }
}
