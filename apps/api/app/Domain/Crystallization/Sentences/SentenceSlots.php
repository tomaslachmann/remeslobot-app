<?php

namespace App\Domain\Crystallization\Sentences;

use App\Domain\Crystallization\Rows\RowSlot;
use App\Domain\Crystallization\Slots\SlotValue;
use InvalidArgumentException;

/**
 * Sloty, které druh věty má, a druhy hodnot, které každý slot bere: pole bloku mimo řádky
 * (`who`, `time`…) a pole řádků (`item`, `quantity`…). Podle nich jádro ukáže a vyplní jen
 * sloty druhu, zahodí položku ke slotu, který druh nemá, i hodnotu druhu, který slot nebere.
 * Smazání (`clear`) smí do každého slotu, i když ho slot nevyjmenuje. Každý slot i pole řádku má
 * jméno pro řemeslníka (`komu`, `k čemu`…), kterým se na slot ptá otázka po domluvení.
 */
final readonly class SentenceSlots
{
    /** Slot „kdo“; Router ho vyplní už v prvním okně. */
    public const string WHO = 'who';

    /**
     * @param  array<string, list<string>>  $fields  slot mimo řádky → druhy hodnot, které bere
     * @param  array<string, list<string>>  $rowFields  pole řádku → druhy hodnot; prázdné = druh věty řádky nemá
     * @param  array<string, string>  $labels  slot nebo pole řádku → jméno pro řemeslníka; má ho každý
     *
     * @throws InvalidArgumentException když slot nebo pole řádku jméno nemá
     */
    public function __construct(public array $fields, public array $rowFields = [], private array $labels = [])
    {
        $unnamed = array_diff(array_keys([...$fields, ...$rowFields]), array_keys($labels));

        if ($unnamed !== []) {
            throw new InvalidArgumentException('Slot bez jména pro řemeslníka: '.implode(', ', $unnamed).'.');
        }
    }

    /** Jméno slotu pro řemeslníka (`komu`, `k čemu`…), u slotu v řádku podle pole; `null`, když slot druhu věty nepatří. */
    public function label(string $key): ?string
    {
        return $this->holds($key) ? $this->labels[RowSlot::field($key) ?? $key] : null;
    }

    /** Patří slot s tímto klíčem druhu věty? Slot v řádku podle pole řádku. */
    public function holds(string $key): bool
    {
        return $this->kindsOf($key) !== null;
    }

    /** Bere slot hodnotu tohoto druhu (`SlotValue::$data['kind']`)? */
    public function accepts(string $key, SlotValue $value): bool
    {
        return in_array($value->data['kind'] ?? null, $this->kindsOf($key) ?? [], true);
    }

    public function holdsRows(): bool
    {
        return $this->rowFields !== [];
    }

    /**
     * Druhy hodnot, které bere aspoň jeden slot druhu věty.
     *
     * @return list<string>
     */
    public function valueKinds(): array
    {
        return array_values(array_unique(array_merge(...array_values($this->fields), ...array_values($this->rowFields))));
    }

    /** @return list<string>|null druhy hodnot slotu; `null`, když slot druhu věty nepatří */
    private function kindsOf(string $key): ?array
    {
        $field = RowSlot::field($key);

        return $field === null ? $this->fields[$key] ?? null : $this->rowFields[$field] ?? null;
    }
}
