<?php

namespace App\Domain\Drawer\Records;

use Carbon\CarbonImmutable;
use Closure;

/**
 * Řádek záznamu z hledání, výpisu nebo podle adresy ({@see RecordKinds::row()}): adresa, podle
 * které jde záznam přečíst celý, a to, podle čeho ho člověk pozná. Druh, jehož záznam má stav
 * (zakázka), ho řádku dá stálou hodnotou; slovo pro řemeslníka k ní má aplikace. Člověk nese
 * iniciálu od modelu (#458) pro avatar v řádku, paměť svůj původ, zakázka v `job` to, co řádek
 * zakázky kreslí navíc (#949): zákazníka pro avatar a větu stavu, paměť v `memory` to, co
 * kreslí pod pamětí (#285): kdo z firmy to Báře řekl a dokdy platí, položka ceníku v `price_list_item`, kolikrát
 * byla použita (#1553), náklad v `cost` (#1543) `cost_id`, na který navážou nástroje nákladů, a peníze, doklad
 * a nejasné údaje, faktura a nabídka v `document` větu bez data a datum zvlášť (#2066). Záznam bez vlastního detailu
 * (dokument, #2286) nese v `home` adresu záznamu, v jehož detailu je k otevření; je jen pro aplikaci. Tvar `job`, `memory`, `price_list_item`, `cost` a `document`
 * dává druh a co z něj je jen ke kreslení, označí {@see AppOnly}: aplikace řádek dostane celý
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
        /** @var array<string, mixed>|null údaje paměti; co je jen pro aplikaci, je {@see AppOnly} */
        public ?array $memory = null,
        /** @var array<string, mixed>|null údaje položky ceníku; co je jen pro aplikaci, je {@see AppOnly} */
        public ?array $priceListItem = null,
        /** @var array<string, mixed>|null údaje nákladu; co je jen pro aplikaci, je {@see AppOnly} */
        public ?array $cost = null,
        /** @var array<string, mixed>|null faktura a nabídka pro aplikaci: věta bez data a datum zvlášť (#2066), vše {@see AppOnly} */
        public ?array $document = null,
        public ?string $home = null,
    ) {
        $this->kind = $address->kind;
    }

    /**
     * Řádek pro aplikaci (výpis, uložená odpověď hledání): celý tvar.
     *
     * @return array{address: string, kind: string, title: string, subtitle: string|null, date: string|null, status?: string, initial?: string, origin?: string, job?: array<string, mixed>, memory?: array<string, mixed>, price_list_item?: array<string, mixed>, cost?: array<string, mixed>, document?: array<string, mixed>, home?: string}
     */
    public function toArray(): array
    {
        return $this->fields(AppOnly::unwrap(...));
    }

    /**
     * Řádek pro model (výsledek nástroje): bez hodnot, které druh dal jen aplikaci ke kreslení.
     *
     * @return array{address: string, kind: string, title: string, subtitle: string|null, date: string|null, status?: string, initial?: string, origin?: string, job?: array<string, mixed>, memory?: array<string, mixed>, price_list_item?: array<string, mixed>, cost?: array<string, mixed>, document?: array<string, mixed>, home?: string}
     */
    public function forModel(): array
    {
        return $this->fields(AppOnly::strip(...));
    }

    /**
     * Stav, iniciálu, původ, údaje zakázky, paměti, položky ceníku a nákladu a `home` nese jen řádek druhu, který je má, ať výstup
     * pro model zůstane krátký.
     *
     * @param  Closure(array<string, mixed>): array<string, mixed>  $view  pohled na hodnoty jen pro aplikaci
     * @return array{address: string, kind: string, title: string, subtitle: string|null, date: string|null, status?: string, initial?: string, origin?: string, job?: array<string, mixed>, memory?: array<string, mixed>, price_list_item?: array<string, mixed>, cost?: array<string, mixed>, document?: array<string, mixed>, home?: string}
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
            // Paměť, ze které model nedostane nic, v jeho pohledu nemá ani prázdné pole.
            ...($this->memory === null ? [] : array_filter(['memory' => $view($this->memory)])),
            ...($this->priceListItem === null ? [] : array_filter(['price_list_item' => $view($this->priceListItem)])),
            ...($this->cost === null ? [] : ['cost' => $view($this->cost)]),
            // Model dostává větu s datem v podtitulku, ne ji podruhé rozloženou: bez hodnot jen pro aplikaci nemá pole vůbec.
            ...($this->document === null ? [] : array_filter(['document' => $view($this->document)])),
            ...$this->homeField($view),
        ];
    }

    /**
     * @param  Closure(array<string, mixed>): array<string, mixed>  $view
     * @return array{home?: string}
     */
    private function homeField(Closure $view): array
    {
        if ($this->home === null) {
            return [];
        }
        /** @var array{home?: string} $field */
        $field = $view(['home' => new AppOnly($this->home)]);

        return $field;
    }
}
