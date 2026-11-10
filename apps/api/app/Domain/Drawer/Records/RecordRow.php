<?php

namespace App\Domain\Drawer\Records;

use Carbon\CarbonImmutable;
use Closure;

/**
 * Řádek záznamu z hledání, výpisu nebo podle adresy ({@see RecordKinds::row()}): adresa, podle
 * které jde záznam přečíst celý, a to, podle čeho ho člověk pozná. Druh, jehož záznam má stav
 * (zakázka), ho řádku dá stálou hodnotou; slovo pro řemeslníka k ní má aplikace. Člověk nese
 * iniciálu od modelu (#458) pro avatar v řádku, paměť svůj původ, zakázka v `job` to, co řádek
 * zakázky kreslí navíc (#949): zákazníka pro avatar a větu stavu. Tvar `job` dává druh zakázek
 * a co z něj je jen ke kreslení, označí {@see AppOnly}: aplikace řádek dostane celý
 * ({@see toArray()}), model bez toho ({@see forModel()}).
 */
final readonly class RecordRow
{
    /** Jméno druhu, vždy shodné s druhem v adrese. */
    public string $kind;

    public function __construct(
        public RecordAddress $address,
        public string $title,
        public ?string $subtitle = null,
        public ?CarbonImmutable $date = null,
        public ?string $status = null,
        public ?string $initial = null,
        public ?string $origin = null,
        /** @var array<string, mixed>|null hodnoty jen pro aplikaci jako {@see AppOnly} */
        public ?array $job = null,
    ) {
        $this->kind = $address->kind;
    }

    /**
     * Řádek pro aplikaci (výpis, uložená odpověď hledání): celý tvar.
     *
     * @return array{address: string, kind: string, title: string, subtitle: string|null, date: string|null, status?: string, initial?: string, origin?: string, job?: array<array-key, mixed>}
     */
    public function toArray(): array
    {
        return $this->fields(AppOnly::unwrap(...));
    }

    /**
     * Řádek pro model (výsledek nástroje): bez hodnot, které druh dal jen aplikaci ke kreslení.
     *
     * @return array{address: string, kind: string, title: string, subtitle: string|null, date: string|null, status?: string, initial?: string, origin?: string, job?: array<array-key, mixed>}
     */
    public function forModel(): array
    {
        return $this->fields(AppOnly::strip(...));
    }

    /**
     * Stav, iniciálu, původ a údaje zakázky nese jen řádek druhu, který je má, ať výstup pro model
     * zůstane krátký.
     *
     * @param  Closure(array<string, mixed>): array<array-key, mixed>  $view  pohled na hodnoty jen pro aplikaci
     * @return array{address: string, kind: string, title: string, subtitle: string|null, date: string|null, status?: string, initial?: string, origin?: string, job?: array<array-key, mixed>}
     */
    private function fields(Closure $view): array
    {
        return [
            'address' => $this->address->toString(),
            'kind' => $this->kind,
            'title' => $this->title,
            'subtitle' => $this->subtitle,
            'date' => $this->date?->toIso8601String(),
            ...($this->status === null ? [] : ['status' => $this->status]),
            ...($this->initial === null ? [] : ['initial' => $this->initial]),
            ...($this->origin === null ? [] : ['origin' => $this->origin]),
            ...($this->job === null ? [] : ['job' => $view($this->job)]),
        ];
    }
}
