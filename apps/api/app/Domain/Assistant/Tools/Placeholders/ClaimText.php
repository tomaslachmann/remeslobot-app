<?php

namespace App\Domain\Assistant\Tools\Placeholders;

use App\Support\Time\LocalDate;
use App\Support\Time\SpokenTime;
use IntlChar;

/**
 * Text Báry se zástupnými místy `{klíč:n}` (kontrakt zástupných míst, návrh §2.2; `n` počítá
 * položky od jedné): `{claim:n}` v odpovědi zákazníkovi, `{total:n}` ve větě hledání. Každé místo má položku s frází a každá
 * položka s frází je v textu použitá. Položka bez fráze (tvrzení jako opora pro kontrolu) v textu
 * být nemusí a místo mít nesmí (rozhodnutí manažera k #623). Kód doplní jen fráze, sám žádné věty
 * nepřidává.
 * `{klíč:n}` je strukturovaný identifikátor z našeho kontraktu, ne přirozený jazyk (ADR 0041).
 *
 * Kontrakt je jeden; nástroj dodá jen klíč místa a slova, kterými se porušení řekne modelu
 * (`{total:n}` v `answer_search`, #930).
 *
 * Text mimo místa nesmí opakovat den, který nese fráze místa ({@see self::REPEATED_TIME}; živé zkoušení 4. 12. 2026:
 * „V úterý by to šlo v úterý 8. prosince v 8:00“, dřív jen u `offer_appointment`, #1781). Která slova den nesou, kód
 * pozná z vlastního výstupu ({@see SpokenTime}): den v týdnu bez předložky („úterý“) a den s měsícem („8. prosince“);
 * hodinu („8:00“) jen v textu, který žádný jiný den nejmenuje. Nic nečte z jazyka a text Báry nedělí. Fráze bez dne
 * (částka) kontrolu nemá, jiný den mimo místo projde, i se stejnou hodinou. Týž den v jiné větě („Ve středu v 10 to
 * nejde, šlo by to {claim:1}“ se středou) neprojde a model větu přepíše (review #1782). Cizí předložku před místem
 * („na {claim:1}“) kód nepozná a poznávat nemá.
 */
final readonly class ClaimText
{
    public const string EMPTY = 'empty';

    public const string MALFORMED = 'malformed';

    public const string MISSING_ITEM = 'missing_item';

    public const string NOT_FILLED = 'not_filled';

    public const string UNUSED = 'unused';

    public const string REPEATED_TIME = 'repeated_time';

    /** Značka doslovné `{` v textu s `$escapes` (znak z oblasti pro vlastní užití, v textu se nevyskytuje). */
    private const string LITERAL_BRACE = "\u{E000}";

    /** Porušení slovy odpovědi zákazníkovi; `%1$s` je klíč místa, `%2$d` číslo položky. */
    private const array CLAIM_WORDING = [
        self::EMPTY => 'Text odpovědi je prázdný, nic neodešlo. Napiš ho a zavolej nástroj znovu.',
        self::MALFORMED => 'Zástupné místo má tvar {%1$s:n}, kde n je pořadí tvrzení od jedné. Nic neodešlo, oprav text a zavolej nástroj znovu.',
        self::MISSING_ITEM => 'Místo {%1$s:%2$d} nemá tvrzení, nic neodešlo. Doplň tvrzení, nebo místo z textu odstraň.',
        self::NOT_FILLED => 'Tvrzení %2$d se do textu nedoplňuje, nic neodešlo. Řekni to vlastními slovy bez {%1$s:%2$d}.',
        self::UNUSED => 'Tvrzení %2$d není v textu použité, nic neodešlo. Dej do textu {%1$s:%2$d}, nebo tvrzení odeber.',
        // TODO(#746): změna textu pro model bez evalu.
        self::REPEATED_TIME => 'Den, datum ani hodinu do textu nepiš, celé je to v {%1$s:%2$d}: kód tam doplní „%3$s“, i s předložkou. Nic neodešlo: přepiš větu tak, aby v ní ten čas byl jen jako {%1$s:%2$d} (bez dne, data, hodiny i předložky před ním), a zavolej nástroj znovu.',
    ];

    /**
     * @param  list<string|null>  $phrases  fráze položek v pořadí, `null` = položka bez fráze
     * @param  string  $key  klíč místa, malými písmeny
     * @param  array<string, string>  $wording  věta pro model ke každému porušení
     * @param  bool  $escapes  `{{` v textu je doslovná `{` (do textu, který skládá kód, třeba podpis se jménem se závorkami; {@see self::escape()})
     */
    public function __construct(private string $text, private array $phrases, private string $key = 'claim', private array $wording = self::CLAIM_WORDING, private bool $escapes = false) {}

    /** Text `$literal` pro text s `$escapes`: jeho složené závorky zůstanou doslovné a zástupná místa netvoří. */
    public static function escape(string $literal): string
    {
        return str_replace('{', '{{', $literal);
    }

    /** Proč text kontrakt porušuje, jako instruktivní text pro model; `null` = neporušuje. */
    public function violation(): ?string
    {
        $text = $this->source();
        if (trim($text) === '') {
            return $this->say(self::EMPTY);
        }
        if (str_contains((string) preg_replace($this->placeholder().'/', '', $text), '{'.$this->key)) {
            return $this->say(self::MALFORMED);
        }
        preg_match_all($this->placeholder().'/', $text, $matches);
        $used = array_map(intval(...), $matches[1]);

        foreach ($used as $number) {
            if (! array_key_exists($number - 1, $this->phrases)) {
                return $this->say(self::MISSING_ITEM, $number);
            }
            if ($this->phrases[$number - 1] === null) {
                return $this->say(self::NOT_FILLED, $number);
            }
        }
        foreach ($this->phrases as $index => $phrase) {
            if ($phrase !== null && ! in_array($index + 1, $used, true)) {
                return $this->say(self::UNUSED, $index + 1);
            }
        }
        foreach ($this->phrases as $index => $phrase) {
            if ($phrase !== null && $this->repeatsTime($phrase)) {
                return $this->say(self::REPEATED_TIME, $index + 1, $phrase);
            }
        }

        return null;
    }

    /**
     * Opakuje text mimo místa čas z fráze `$phrase`? Den nese den v týdnu, jak ho píše {@see SpokenTime::onDay()}, bez
     * předložky („úterý“, „středu“; najde i „v úterý“ a „na úterý“), a den s měsícem z {@see SpokenTime::date()}
     * („8. prosince“); obojí se hledá v celém textu mimo místa, malými písmeny, bez regexu nad textem. Hodina z fráze
     * („10:00“) je zdvojení jen v textu, který žádný jiný den nejmenuje (#1781: „…přijet {time:1}, tedy v 9:00“);
     * „Ve čtvrtek v 10:00 ne, šlo by to {claim:1}“ s pátkem v 10:00 projde (review #1782).
     */
    private function repeatsTime(string $phrase): bool
    {
        $phrase = mb_strtolower($phrase);
        $outside = $this->outside($this->source());
        $daysOutside = array_filter(self::dayWords(), fn (string $day): bool => self::containsWhole($outside, $day));
        if (array_filter($daysOutside, fn (string $day): bool => self::containsWhole($phrase, $day)) !== []) {
            return true;
        }
        // Hodiny z fráze, tedy z vlastního výstupu SpokenTime („8:00 nebo 10:00“), ne z textu Báry.
        $hours = array_filter(explode(' ', str_replace(',', ' ', $phrase)), self::isHour(...));

        return $daysOutside === [] && array_filter($hours, fn (string $hour): bool => self::containsWhole($outside, $hour)) !== [];
    }

    /**
     * Je slovo fráze hodina ve tvaru {@see SpokenTime} („8:00“): číslice před i za jedinou dvojtečkou, čteno po znacích.
     * Dvojtečka ve frázi bez času („Na faktuře 2026000001 je: …“, název položky „Materiál: dlažba“) hodina není
     * (review #2099 3. kola L1).
     */
    private static function isHour(string $word): bool
    {
        $parts = explode(':', rtrim($word, '.'));

        return count($parts) === 2 && ctype_digit($parts[0]) && ctype_digit($parts[1]);
    }

    /** Text bez zástupných míst, malými písmeny. */
    private function outside(string $text): string
    {
        return mb_strtolower((string) preg_replace($this->placeholder().'/', ' ', $text));
    }

    /**
     * Obsahuje `$haystack` slova `$needle` celá: před nimi není písmeno ani číslice, za nimi písmeno („1. prosince“
     * není v „11. prosince“, „v pátek“ není v „v pátku“). Hranice se čte po znacích, ne regexem.
     */
    private static function containsWhole(string $haystack, string $needle): bool
    {
        for ($at = mb_strpos($haystack, $needle); $at !== false; $at = mb_strpos($haystack, $needle, $at + 1)) {
            $before = $at === 0 ? ' ' : mb_substr($haystack, $at - 1, 1);
            $after = mb_substr($haystack, $at + mb_strlen($needle), 1);
            if (! IntlChar::isalnum($before) && ($after === '' || ! IntlChar::isalpha($after))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Slova, která nesou den, z vlastního výstupu {@see SpokenTime}: sedm dnů v týdnu bez data a předložky a každý den s měsícem
     * přestupného roku, spočítané jednou za proces. Ne slovník.
     *
     * @return list<string>
     */
    private static function dayWords(): array
    {
        /** @var list<string>|null $words */
        static $words = null;

        return $words ??= array_map(mb_strtolower(...), [
            ...array_map(fn (int $offset): string => self::weekdayOf(LocalDate::fromString('2026-01-05')->plusDays($offset)), range(0, 6)),
            ...array_map(fn (int $offset): string => SpokenTime::date(LocalDate::fromString('2028-01-01')->plusDays($offset)), range(0, 365)),
        ]);
    }

    /** Den v týdnu, jak ho {@see SpokenTime::onDay()} píše před datem, bez předložky („úterý“, „středu“). */
    private static function weekdayOf(LocalDate $date): string
    {
        $weekday = trim(str_replace(SpokenTime::date($date), '', SpokenTime::onDay($date)));

        return mb_substr($weekday, (int) mb_strrpos($weekday, ' ') + 1);
    }

    /**
     * První zástupné místo jakéhokoli klíče (`{time:1}`, `{claim:2}`), které v hotovém textu `$text` zůstalo nevyplněné,
     * nebo `null`. Místo je strukturovaný identifikátor kontraktu, ne jazyk (ADR 0041). Kontrakt jedné cesty hlídá jen
     * svůj klíč ({@see violation()}); místo cizího klíče (`{time:1}` ve `write_customer`, který čas nevyplňuje) pozná až
     * tohle, jednou pro všechny cesty na švu odchozího textu (živá zkouška #2168: zákazník dostal doslova „{time:1}“).
     */
    public static function unfilled(string $text): ?string
    {
        return preg_match('/\{[a-z_]+:\d+\}/i', $text, $match) === 1 ? $match[0] : null;
    }

    /**
     * Text s doplněnými frázemi. Platí, jen když {@see violation()} nic nenašlo. Fráze, která končí
     * tečkou (datum „14. 9.“), před tečkou věty tu svou nenese, ať věta nekončí dvěma.
     */
    public function rendered(): string
    {
        $rendered = (string) preg_replace_callback($this->placeholder().'(?=(\.?))/', function (array $match): string {
            $phrase = (string) $this->phrases[(int) $match[1] - 1];

            return $match[2] === '.' && str_ends_with($phrase, '.') ? substr($phrase, 0, -1) : $phrase;
        }, $this->source());

        return $this->escapes ? str_replace(self::LITERAL_BRACE, '{', $rendered) : $rendered;
    }

    /** Text, v němž je doslovná `{` (`{{`) nahrazená znakem, který zástupné místo ani kontrolu netvoří; bez `$escapes` text sám. */
    private function source(): string
    {
        return $this->escapes ? str_replace('{{', self::LITERAL_BRACE, $this->text) : $this->text;
    }

    /** Vzor místa bez koncového oddělovače, ať jde rozšířit ({@see rendered()}). */
    private function placeholder(): string
    {
        return '/\{'.preg_quote($this->key, '/').':([1-9]\d*)\}';
    }

    /** Věta porušení ze slov nástroje; porušení, které nástroj slovy nemá, řekne slovy odpovědi zákazníkovi. */
    private function say(string $violation, int $number = 0, string $phrase = ''): string
    {
        return sprintf($this->wording[$violation] ?? self::CLAIM_WORDING[$violation], $this->key, $number, $phrase);
    }
}
