<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer;

/**
 * Text odpovědi s místy `{claim:n}` (kontrakt zástupných míst, návrh §2.2; `n` počítá tvrzení od
 * jedné). Každé místo má tvrzení s frází a každé tvrzení s frází je v textu použité. Tvrzení bez
 * fráze je jen opora pro kontrolu, v textu být nemusí a místo mít nesmí (rozhodnutí manažera
 * k #623). Kód doplní jen fráze, sám žádné věty nepřidává. `{claim:n}` je strukturovaný
 * identifikátor z našeho kontraktu, ne přirozený jazyk (ADR 0041).
 */
final readonly class ClaimText
{
    private const string PLACEHOLDER = '/\{claim:([1-9]\d*)\}/';

    /**
     * @param  list<string|null>  $phrases  fráze tvrzení v pořadí odpovědi, `null` = tvrzení bez fráze
     */
    public function __construct(private string $text, private array $phrases) {}

    /** Proč text kontrakt porušuje, jako instruktivní text pro model; `null` = neporušuje. */
    public function violation(): ?string
    {
        if (trim($this->text) === '') {
            return 'Text odpovědi je prázdný, nic neodešlo. Napiš ho a zavolej nástroj znovu.';
        }
        if (str_contains((string) preg_replace(self::PLACEHOLDER, '', $this->text), '{claim')) {
            return 'Zástupné místo má tvar {claim:n}, kde n je pořadí tvrzení od jedné. Nic neodešlo, oprav text a zavolej nástroj znovu.';
        }
        preg_match_all(self::PLACEHOLDER, $this->text, $matches);
        $used = array_map(intval(...), $matches[1]);

        foreach ($used as $number) {
            if (! array_key_exists($number - 1, $this->phrases)) {
                return "Místo {claim:{$number}} nemá tvrzení, nic neodešlo. Doplň tvrzení, nebo místo z textu odstraň.";
            }
            if ($this->phrases[$number - 1] === null) {
                return "Tvrzení {$number} se do textu nedoplňuje, nic neodešlo. Řekni to vlastními slovy bez {claim:{$number}}.";
            }
        }
        foreach ($this->phrases as $index => $phrase) {
            if ($phrase !== null && ! in_array($index + 1, $used, true)) {
                $number = $index + 1;

                return "Tvrzení {$number} není v textu použité, nic neodešlo. Dej do textu {claim:{$number}}, nebo tvrzení odeber.";
            }
        }

        return null;
    }

    /** Text s doplněnými frázemi. Platí, jen když {@see violation()} nic nenašlo. */
    public function rendered(): string
    {
        return (string) preg_replace_callback(self::PLACEHOLDER, fn (array $match) => (string) $this->phrases[(int) $match[1] - 1], $this->text);
    }
}
