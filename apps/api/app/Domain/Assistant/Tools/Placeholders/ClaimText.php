<?php

namespace App\Domain\Assistant\Tools\Placeholders;

/**
 * Text Báry se zástupnými místy `{klíč:n}` (kontrakt zástupných míst, návrh §2.2; `n` počítá
 * položky od jedné): `{claim:n}` v odpovědi zákazníkovi. Každé místo má položku s frází a každá
 * položka s frází je v textu použitá. Položka bez fráze (tvrzení jako opora pro kontrolu) v textu
 * být nemusí a místo mít nesmí (rozhodnutí manažera k #623). Kód doplní jen fráze, sám žádné věty
 * nepřidává.
 * `{klíč:n}` je strukturovaný identifikátor z našeho kontraktu, ne přirozený jazyk (ADR 0041).
 *
 * Kontrakt je jeden; nástroj dodá jen klíč místa a slova, kterými se porušení řekne modelu.
 * TODO(#930): vlastní klíč a slova dnes nedodává nikdo (věta hledání je od #946 bez míst); použije
 * je `{total:n}` v `answer_search`.
 */
final readonly class ClaimText
{
    public const string EMPTY = 'empty';

    public const string MALFORMED = 'malformed';

    public const string MISSING_ITEM = 'missing_item';

    public const string NOT_FILLED = 'not_filled';

    public const string UNUSED = 'unused';

    /** Porušení slovy odpovědi zákazníkovi; `%1$s` je klíč místa, `%2$d` číslo položky. */
    private const array CLAIM_WORDING = [
        self::EMPTY => 'Text odpovědi je prázdný, nic neodešlo. Napiš ho a zavolej nástroj znovu.',
        self::MALFORMED => 'Zástupné místo má tvar {%1$s:n}, kde n je pořadí tvrzení od jedné. Nic neodešlo, oprav text a zavolej nástroj znovu.',
        self::MISSING_ITEM => 'Místo {%1$s:%2$d} nemá tvrzení, nic neodešlo. Doplň tvrzení, nebo místo z textu odstraň.',
        self::NOT_FILLED => 'Tvrzení %2$d se do textu nedoplňuje, nic neodešlo. Řekni to vlastními slovy bez {%1$s:%2$d}.',
        self::UNUSED => 'Tvrzení %2$d není v textu použité, nic neodešlo. Dej do textu {%1$s:%2$d}, nebo tvrzení odeber.',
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

        return null;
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

    private function say(string $violation, int $number = 0): string
    {
        return sprintf($this->wording[$violation], $this->key, $number);
    }
}
