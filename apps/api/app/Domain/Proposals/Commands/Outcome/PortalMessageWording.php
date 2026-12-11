<?php

namespace App\Domain\Proposals\Commands\Outcome;

use App\Domain\Rooms\Channels\Channels;

/**
 * Věty o zprávě s vystaveným dokladem v rodu svého dokladu: faktura „poslat ji … neodešla“, dobropis „poslat ho …
 * neodešel“. Kterou větu říct, rozhoduje jen {@see self::phrase()}: s kanálem věta s jeho slovem, bez kanálu věta
 * podle kódu, proč zpráva neodejde (`PortalMessageOutcome`). Totéž rozhodnutí platí pro text karty, větu pro Báru
 * při vzniku karty i větu souhlasu ({@see IssuedDocumentMessage::note()}); slova dodá každý doklad sám, takže se
 * podle druhu dokladu nikde nevětví (faktura #277, dobropis #1447).
 */
final readonly class PortalMessageWording
{
    /**
     * @param  string  $sent  s kanálem: `%s` jsou argumenty volajícího ({@see self::phrase()}) a za nimi slovo kanálu
     * @param  array<string, string>  $unsent  bez kanálu podle kódu, proč zpráva neodejde; `%s` jsou argumenty volajícího
     * @param  string|null  $otherwise  bez kanálu s kódem, který `$unsent` nemá; `null`, když pak věta není
     * @param  string|null  $held  věta souhlasu, když zpráva čeká na ráno: `%s` slovo kanálu, `%s` kdy odejde
     */
    public function __construct(public string $sent, public array $unsent, public ?string $otherwise, public ?string $held = null) {}

    /**
     * Věta pro kanál `$channel`, bez kanálu pro kód `$code`, s argumenty `$args` (třeba částka a odběratel karty);
     * `null`, když kanál registr kanálů nezná, nebo pro kód věta není.
     */
    public function phrase(Channels $channels, mixed $channel, mixed $code, string ...$args): ?string
    {
        if ($channel !== null) {
            $module = is_string($channel) ? $channels->find($channel) : null;

            return $module === null ? null : sprintf($this->sent, ...[...$args, $module->viaWords()]);
        }
        $text = is_string($code) ? $this->unsent[$code] ?? $this->otherwise : $this->otherwise;

        return $text === null ? null : sprintf($text, ...$args);
    }
}
