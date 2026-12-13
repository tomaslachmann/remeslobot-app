<?php

namespace App\Domain\Assistant\Tools\ChannelWish;

use App\Domain\Ai\ToolCall;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\People\Identifiers\PreferredIdentifier;
use App\Domain\People\Person;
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

    /** Jméno mimo registr (nullable schéma nemá výčet, jména rozlišují velikost písmen): co poslal model, pak jména z registru. */
    private const string UNKNOWN = 'Kanál „%s“ neexistuje, nic neodešlo. Pošli jméno kanálu přesně, jedno z: %s.';

    public function __construct(private Channels $channels, private IdentifierTypes $types) {}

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
     * Kontakt člověka `$person`, kam zpráva z volání odejde, v zápisu pro čtení: bez přání první zapsaný, s přáním ten
     * z kontaktů druhu, kterým kanál člověka označuje (u e-mailu adresa, ne telefon), na který zpráva opravdu odejde
     * (stejná definice jako odeslání, {@see PreferredIdentifier}, #1996); `null`, když takový nemá nebo kanál žádný nepoužívá.
     */
    public function contact(ToolCall $call, Person $person): ?string
    {
        $channel = self::of($call);
        if ($channel === null) {
            return $person->shownIdentifier();
        }
        $type = $this->channels->find($channel)?->senderIdentifierType();
        $target = $type === null ? null : PreferredIdentifier::of($person->reachableIdentifiers()->where('type', $type)->values(), null);

        return $target === null ? null : $this->types->get($target->type)->shown($target->value_normalized);
    }

    /**
     * Proč kanál z volání nejde, a `$next` (co dělat dál), nebo `null`: volání si o kanál neřeklo, nebo je v nabídce `$offer`.
     * Jméno mimo registr dostane vlastní větu se jmény kanálů, bez `$next`: model jen poslal špatné jméno.
     */
    public function refusal(ToolCall $call, ChannelOffer $offer, string $next): ?string
    {
        $wish = self::of($call);
        if ($wish === null || in_array($wish, $offer->channels, true)) {
            return null;
        }
        if ($this->channels->find($wish) === null) {
            return sprintf(self::UNKNOWN, $wish, implode(', ', $this->channels->names()));
        }
        $others = array_map(fn (string $name): string => $this->channels->get($name)->viaWords(), $offer->channels);
        $words = $this->channels->get($wish)->viaWords();

        return sprintf(self::UNREACHABLE, mb_strtoupper(mb_substr($words, 0, 1)).mb_substr($words, 1))
            .($others === [] ? self::NONE : sprintf(self::OTHERS, implode(', ', $others))).' '.$next;
    }
}
