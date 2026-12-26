<?php

namespace App\Domain\Assistant\Tools\WriteCustomer\Times;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\ClaimChecks\CheckVerdict;
use App\Domain\Assistant\ClaimChecks\Kinds\Guides\CheckFactsGuide;
use App\Domain\Assistant\InitiatedMessage\Writing\CustomerWriting;
use App\Domain\Assistant\Outgoing\Dictated\FilledTime;
use App\Domain\Assistant\Outgoing\Dictated\TimeOrigin;
use App\Domain\Assistant\Outgoing\Draft;
use App\Domain\Assistant\Outgoing\Malformed;
use App\Domain\Assistant\Outgoing\OutgoingText;
use App\Domain\Assistant\Tools\InputTimes;
use App\Domain\Assistant\Tools\OfferAppointment\OfferedTimeText;
use App\Domain\Assistant\Tools\Placeholders\ClaimText;
use App\Support\Time\LocalDate;
use App\Support\Time\SpokenTime;
use App\Support\Time\Timezone;
use InvalidArgumentException;

/**
 * Den a hodina ve vlastní zprávě zákazníkovi jako údaj, ne text (`write_customer`, #2064 D3b; zakladatel 20. 12. 2026 na
 * otázku po jedné kontrole a čase jako údaji, který počítá a vypisuje kód: „jo“). Bára pošle `times` a do textu dá místo
 * `{time:n}`; frázi do něj složí kód ({@see SpokenTime}) stejným kontraktem míst jako u nástrojů termínů
 * ({@see ClaimText}, {@see OfferedTimeText}). Kontrola dostane text s místem a čas zvlášť s původem
 * ({@see FilledTime}, {@see CheckFactsGuide::TIMES}): jestli plyne z jeho slov, posoudí ona.
 *
 * Fráze začíná předložkou („v pátek“), takže místo unese jen okamžik; lhůtu, rozsah a přibližný čas („do pátku“) píše Bára
 * slovy a posoudí je kontrola jako ostatní slova (review #2440 S1).
 *
 * Pole má jen modul psaní, který ho nabízí ({@see CustomerWriting::fields()}): rozhovor s řemeslníkem. Den napsaný
 * v textu mimo místo zakázaný není (den, který napsal zákazník), posuzuje se dál jako slova Báry.
 */
final readonly class MessageTimes
{
    public const string FIELD = 'times';

    /** TODO(#746): nový text pro model bez evalu. */
    public const string DESCRIPTION = 'Jen v rozhovoru s řemeslníkem. Den nebo hodina, kdy se podle něj něco stane („přijdu v úterý v osm“), v pořadí míst: první patří do {time:1} v textu, druhý do {time:2}. Kód místo vyplní celé i s předložkou („v úterý 10. listopadu v 8:00“), takže před {time:1} žádnou předložku nepiš. Lhůta, rozsah ani přibližný čas („do pátku“, „od pondělí“, „mezi osmou a desátou“, „kolem osmé“) sem nepatří, ty napiš v textu slovy. Bez takového času vynech.';

    private const string DATE = 'Den RRRR-MM-DD, spočítaný z toho, kdy to řekl.';

    private const string TIME = 'HH:MM v pásmu firmy, nebo null, když řekl jen den.';

    /** TODO(#746): nový text pro model bez evalu. */
    public const string INVALID = 'Zpráva neodešla: times mají u každého času date ve tvaru RRRR-MM-DD a time ve tvaru HH:MM, nebo null. Oprav to a zavolej nástroj znovu.';

    /** Porušení kontraktu míst slovy pro model; `%1$s` je klíč, `%2$d` číslo, `%3$s` fráze. TODO(#746): nové texty bez evalu. */
    private const array WORDING = [
        ClaimText::MALFORMED => 'Zpráva neodešla: místo času má v textu tvar {%1$s:n}, kde n je pořadí v times od jedné. Oprav text a zavolej nástroj znovu.',
        ClaimText::MISSING_ITEM => 'Zpráva neodešla: místo {%1$s:%2$d} nemá v times svůj čas. Doplň ho do times, nebo místo z textu odstraň, a zavolej nástroj znovu.',
        ClaimText::UNUSED => 'Zpráva neodešla: čas číslo %2$d z times v textu není. Dej na jeho místo {%1$s:%2$d}, nebo ho z times odeber, a zavolej nástroj znovu.',
        ClaimText::REPEATED_TIME => 'Zpráva neodešla: den ani hodinu vedle {%1$s:%2$d} do textu nepiš, kód tam doplní celé „%3$s“, i s předložkou. Přepiš větu tak, aby v ní ten čas byl jen jako {%1$s:%2$d}, a zavolej nástroj znovu.',
    ];

    /** @param  list<string>  $phrases  fráze míst v pořadí */
    private function __construct(private array $phrases) {}

    /** @return array<string, mixed> */
    public static function schema(): array
    {
        return ['type' => 'array', 'description' => self::DESCRIPTION, 'items' => [
            'type' => 'object',
            'properties' => [
                'date' => ['type' => 'string', 'description' => self::DATE],
                'time' => ['type' => ['string', 'null'], 'description' => self::TIME],
            ],
            'required' => ['date', 'time'],
            'additionalProperties' => false,
        ]];
    }

    /** Časy z volání; `null`, když je modul psaní `$writing` nevyplňuje, {@see Malformed}, když nemají tvar. */
    public static function of(ToolCall $call, CustomerWriting $writing, Timezone $timezone): self|Malformed|null
    {
        if (! array_key_exists(self::FIELD, $writing->fields())) {
            return null;
        }
        $times = $call->input[self::FIELD] ?? [];
        $phrases = is_array($times) ? array_map(fn (mixed $time): ?string => self::phrase($time, $timezone), array_values($times)) : [null];

        return in_array(null, $phrases, true) ? new Malformed(self::INVALID) : new self(array_values(array_filter($phrases, is_string(...))));
    }

    /**
     * Návrh `$draft` s vyplněnými místy a s časy v podkladech kontroly, nebo porušení kontraktu míst (formální chyba,
     * kontrola neběží). Místa jiného klíče hlídá dál šev ({@see OutgoingText}).
     */
    public function fill(Draft $draft): Draft|Malformed
    {
        $text = new ClaimText($draft->text, $this->phrases, OfferedTimeText::KEY, self::WORDING);
        $violation = $text->violation();
        if ($violation !== null) {
            return new Malformed($violation);
        }
        $times = [];
        foreach ($this->places() as $place => $phrase) {
            $times[] = (new FilledTime($draft->written, $place, $phrase, TimeOrigin::HisWords))->evidence();
        }

        return new Draft($text->rendered(), $draft->written, $draft->claims, $times === [] ? $draft->basis : [...$draft->basis, 'times' => $times], $draft->aboveGate);
    }

    /**
     * Nález kontroly nad textem s místy, slovy hotové zprávy: řemeslník na kartě místo `{time:1}` nevidí a citace by se
     * v jejím znění nenašla.
     */
    public function shown(CheckVerdict $found): CheckVerdict
    {
        $filled = fn (string $said): string => strtr($said, $this->places());

        return new CheckVerdict(array_map($filled, $found->findings), $found->answers, array_map($filled, $found->quotes));
    }

    /** @return array<string, string> místo => fráze */
    private function places(): array
    {
        $places = [];
        foreach ($this->phrases as $index => $phrase) {
            $places['{'.OfferedTimeText::KEY.':'.($index + 1).'}'] = $phrase;
        }

        return $places;
    }

    /** Fráze jednoho času („v úterý 10. listopadu v 8:00“, bez hodiny jen den), nebo `null`, když nemá tvar. */
    private static function phrase(mixed $time, Timezone $timezone): ?string
    {
        if (! is_array($time) || ! is_string($time['date'] ?? null)) {
            return null;
        }
        try {
            $date = LocalDate::fromString($time['date']);
        } catch (InvalidArgumentException) {
            return null;
        }
        if (($time['time'] ?? null) === null) {
            return SpokenTime::onDay($date);
        }
        $start = InputTimes::start($date, $time['time'], $timezone);

        return $start === null ? null : SpokenTime::on($start, $timezone);
    }
}
