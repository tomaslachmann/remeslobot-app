<?php

namespace App\Domain\Assistant\Tools\Placeholders;

use App\Support\Time\LocalDate;
use App\Support\Time\SpokenTime;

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
 * Text mimo místa nesmí opakovat den, datum ani hodinu, které nese fráze místa ({@see self::REPEATED_TIME}; živé zkoušení
 * 4. 12. 2026: „V úterý by to šlo v úterý 8. prosince v 8:00“, dřív jen u `offer_appointment`, #1781). Která slova čas
 * nesou, kód pozná z vlastního výstupu ({@see SpokenTime}): den v týdnu, jak ho SpokenTime píše, den s měsícem („8.
 * prosince“) a hodina („8:00“); nic nečte z jazyka. Fráze bez nich (částka) kontrolu nemá; jiný den mimo místo
 * („Pondělí volné není. {claim:1}“) projde. Cizí předložku před místem („na {claim:1}“) kód nepozná a poznávat nemá.
 */
final readonly class ClaimText
{
    public const string EMPTY = 'empty';

    public const string MALFORMED = 'malformed';

    public const string MISSING_ITEM = 'missing_item';

    public const string NOT_FILLED = 'not_filled';

    public const string UNUSED = 'unused';

    public const string REPEATED_TIME = 'repeated_time';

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
     */
    public function __construct(private string $text, private array $phrases, private string $key = 'claim', private array $wording = self::CLAIM_WORDING) {}

    /** Proč text kontrakt porušuje, jako instruktivní text pro model; `null` = neporušuje. */
    public function violation(): ?string
    {
        if (trim($this->text) === '') {
            return $this->say(self::EMPTY);
        }
        if (str_contains((string) preg_replace($this->placeholder().'/', '', $this->text), '{'.$this->key)) {
            return $this->say(self::MALFORMED);
        }
        preg_match_all($this->placeholder().'/', $this->text, $matches);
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
            if ($phrase !== null && $this->repeatsTime($index + 1, $phrase)) {
                return $this->say(self::REPEATED_TIME, $index + 1, $phrase);
            }
        }

        return null;
    }

    /**
     * Opakuje text mimo místa den, datum nebo hodinu z fráze `$phrase` místa `$number`? Hodina („8:00“) se hledá
     * v celém textu, den v týdnu a den s měsícem („8. prosince“) jen v úseku věty s místem (mezi čárkami, středníky
     * a konci vět): „Ve středu v 10 už to nejde, můžu nabídnout {claim:1}“ mluví o jiném čase téhož dne a projde.
     * Slova se porovnávají celá, takže „8:00“ nenajde „18:00“ a samotný měsíc ani číslo dne jiné datum neshodí.
     */
    private function repeatsTime(int $number, string $phrase): bool
    {
        $words = preg_split('/[\s,;]+/u', mb_strtolower(trim($phrase)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $clauses = preg_split('/[,;!?]|\.(?=\s+\p{Lu})/u', $this->text) ?: [];
        $near = $this->outside(implode(' | ', array_filter($clauses, fn (string $clause): bool => str_contains($clause, '{'.$this->key.':'.$number.'}'))));
        $everywhere = self::written($this->outside($this->text));
        foreach ($words as $at => $word) {
            $hour = preg_match('/^\d{1,2}:\d{2}$/', $word) === 1 && in_array($word, $everywhere, true);
            $weekday = in_array($word, self::weekdays(), true) && in_array($word, self::written($near), true);
            $month = $words[$at + 1] ?? null;
            $date = preg_match('/^\d{1,2}\.$/', $word) === 1 && $month !== null
                && preg_match('/(?<!\p{N})'.preg_quote($word, '/').'\s*'.preg_quote($month, '/').'(?!\p{L})/u', $near) === 1;
            if ($hour || $weekday || $date) {
                return true;
            }
        }

        return false;
    }

    /** Text bez zástupných míst, malými písmeny. */
    private function outside(string $text): string
    {
        return mb_strtolower((string) preg_replace($this->placeholder().'/', ' ', $text));
    }

    /**
     * Celá slova textu (písmena, číslice a dvojtečka hodiny).
     *
     * @return list<string>
     */
    private static function written(string $text): array
    {
        return preg_split('/[^\p{L}\p{N}:]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * Dny v týdnu, jak je {@see SpokenTime::onDay()} píše za předložkou („pondělí“, „středu“): vlastní výstup kódu
     * pro sedm dní za sebou, ne slovník.
     *
     * @return list<string>
     */
    private static function weekdays(): array
    {
        return array_map(
            fn (int $offset): string => mb_strtolower(explode(' ', SpokenTime::onDay(LocalDate::fromString('2026-01-05')->plusDays($offset)))[1]),
            range(0, 6),
        );
    }

    /**
     * Text s doplněnými frázemi. Platí, jen když {@see violation()} nic nenašlo. Fráze, která končí
     * tečkou (datum „14. 9.“), před tečkou věty tu svou nenese, ať věta nekončí dvěma.
     */
    public function rendered(): string
    {
        return (string) preg_replace_callback($this->placeholder().'(?=(\.?))/', function (array $match): string {
            $phrase = (string) $this->phrases[(int) $match[1] - 1];

            return $match[2] === '.' && str_ends_with($phrase, '.') ? substr($phrase, 0, -1) : $phrase;
        }, $this->text);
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
