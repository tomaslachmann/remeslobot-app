<?php

namespace App\Domain\Dictation\Passes;

use App\Domain\Assistant\Context\PersonaBrief;
use App\Domain\Company\Company;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Crystallization\References\KnownReferences;
use App\Domain\People\Person;
use App\Domain\PriceList\PriceListItem;
use App\Support\Tenancy\CompanyContext;

/**
 * Kontext firmy pro okno diktátu (vrstva 4, návrh §1.2 a §3.2): firma, persona parťáka
 * ({@see PersonaBrief}, stejně jako u ostatních tahů), lidé s `person_id` a položky ceníku
 * s `item_id`. Co okno modelu pošle, to jsou zároveň jediná id, na která smí hodnota odkazovat
 * ({@see KnownReferences}).
 *
 * Vrstva 4 nese ceník a lidi nejvýš do 2 500 tokenů (návrh §1.6); do té doby, než je vybere
 * scénář, jde do kontextu nejvýš {@see self::PEOPLE} lidí a {@see self::PRICE_LIST_ITEMS} potvrzených
 * položek, naposledy změnění napřed (moje volba). Nepotvrzená položka do kontextu nejde: počítat
 * se z ní nesmí (CONTEXT: Ceník). Cena je v haléřích, jako ji model sám vrací.
 * TODO(#28): nad limit jen lidé a položky relevantní k diktátu podle scénáře.
 */
final readonly class DictationContext
{
    /** Kolik lidí nejvýš jde do kontextu (≈ 12 tokenů na člověka). */
    public const int PEOPLE = 100;

    /** Kolik položek nejvýš jde do kontextu (≈ 20 tokenů na položku, s lidmi pod 2 500 tokenů). */
    public const int PRICE_LIST_ITEMS = 60;

    public function __construct(private AssistantPersonas $personas) {}

    /** @return array{string, KnownReferences} kontext pro model a id v něm */
    public function of(string $companyId): array
    {
        [$name, $people, $items] = CompanyContext::run($companyId, fn () => [
            Company::current()->name,
            Person::query()->whereNotNull('display_name')->orderByDesc('updated_at')->orderBy('id')->limit(self::PEOPLE)
                ->get(['id', 'display_name'])->map(fn (Person $person) => ['person_id' => $person->id, 'name' => $person->display_name])->all(),
            PriceListItem::confirmed()->orderByDesc('updated_at')->orderBy('id')->limit(self::PRICE_LIST_ITEMS)
                ->get(['id', 'name', 'unit', 'unit_price'])->map(fn (PriceListItem $item) => ['item_id' => $item->id, 'name' => $item->name, 'unit' => $item->unit->value, 'unit_price_hellers' => $item->unit_price])->all(),
        ]);
        $context = ['people' => $people, 'price_list' => $items];

        return [
            "Firma: {$name}\n\n".PersonaBrief::of($this->personas->of($companyId))
                ."\n\nKontext firmy:\n".json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            new KnownReferences([...array_column($people, 'person_id'), ...array_column($items, 'item_id')]),
        ];
    }
}
