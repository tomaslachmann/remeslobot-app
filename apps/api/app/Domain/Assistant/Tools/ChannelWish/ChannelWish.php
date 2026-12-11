<?php

namespace App\Domain\Assistant\Tools\ChannelWish;

use App\Domain\Ai\ToolCall;
use App\Domain\Rooms\Channels\Channel;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Outbound\ChannelOffer;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\PersonContact;

/**
 * Kanál na přání (#1593, story #37 UC-5): zákazník řekne „pište mi na mail“, nebo řemeslník „pošli mu to SMS“. Že si
 * o kanál řekli, pozná model a pošle ho v poli `channel` nástroje (`reply_customer`, `draft_customer_message`); kód ho
 * jen ověří proti nabídce kanálů, kterými jde člověku teď napsat ({@see PersonContact::offer()},
 * {@see CustomerOutbox::offer()}), a předá hranici odchozích zpráv jako `$via` s `$reachableOnly`. Kanál mimo nabídku
 * je odmítnutí s důvodem, ne tiché přepnutí na jiný; adresu model nedodává. Bez přání platí výchozí pravidlo kanálu.
 */
final readonly class ChannelWish
{
    public const string FIELD = 'channel';

    /** Proč kanálem napsat nejde: jak kanál říct ve větě ({@see Channel::viaWords()}), pak co jde. */
    private const string UNREACHABLE = '%s teď zpráva nedojde: buď na to není zapsaný kontakt, nebo tudy zprávy neodcházejí. Nic neodešlo.';

    private const string OTHERS = ' Jde to jen: %s.';

    private const string NONE = ' Teď nedojde žádným kanálem.';

    public function __construct(private Channels $channels) {}

    /**
     * Schéma pole `channel`: jméno kanálu z registru, u striktního nástroje i `null` (bez přání). Striktní nástroj má jména
     * jen v popisu, ne jako výčet: zákaznický tah se s výčtem nevejde do rozpočtu schémat (`TurnTools`); jméno mimo registr
     * odmítne {@see self::refusal()} stejně jako kanál mimo nabídku.
     *
     * @return array<string, mixed>
     */
    public function schema(string $description, bool $nullable = false): array
    {
        return $nullable
            ? ['type' => ['string', 'null'], 'description' => $description.' Jméno kanálu: '.implode(', ', $this->channels->names()).'.']
            : ['type' => 'string', 'enum' => $this->channels->names(), 'description' => $description];
    }

    /** Kanál, o který si volání řeklo, nebo `null`. */
    public static function of(ToolCall $call): ?string
    {
        $channel = $call->input[self::FIELD] ?? null;

        return is_string($channel) && $channel !== '' ? $channel : null;
    }

    /** Jak kanál z volání říct ve větě karty („e-mailem“), nebo `null` bez přání. */
    public function words(ToolCall $call): ?string
    {
        $channel = self::of($call);

        return $channel === null ? null : $this->channels->find($channel)?->viaWords();
    }

    /**
     * Proč kanál z volání nejde, a `$next` (co dělat dál), nebo `null`: volání si o kanál neřeklo, nebo je v nabídce `$offer`.
     */
    public function refusal(ToolCall $call, ChannelOffer $offer, string $next): ?string
    {
        $wish = self::of($call);
        if ($wish === null || in_array($wish, $offer->channels, true)) {
            return null;
        }
        $others = array_map(fn (string $name): string => $this->channels->get($name)->viaWords(), $offer->channels);
        $words = $this->channels->find($wish)?->viaWords() ?? $wish;

        return sprintf(self::UNREACHABLE, mb_strtoupper(mb_substr($words, 0, 1)).mb_substr($words, 1))
            .($others === [] ? self::NONE : sprintf(self::OTHERS, implode(', ', $others))).' '.$next;
    }
}
