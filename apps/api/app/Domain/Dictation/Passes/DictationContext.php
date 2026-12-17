<?php

namespace App\Domain\Dictation\Passes;

use App\Domain\Assistant\Context\CompanyLine;
use App\Domain\Assistant\Context\PersonaBrief;
use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Crystallization\References\KnownReferences;
use App\Domain\Crystallization\Values\Item\ItemValue;
use App\Domain\Crystallization\Values\Person\PersonValue;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\People\Person;
use App\Domain\PriceList\PriceListItem;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;

/**
 * Kontext firmy pro okno diktátu (vrstva 4, návrh §1.2 a §3.2): firma ({@see CompanyLine}), persona parťáka
 * ({@see PersonaBrief}, stejně jako u ostatních tahů), lidé s `person_id` a položky ceníku
 * s `item_id`. Co okno modelu pošle, to jsou zároveň jediná id, na která smí hodnota odkazovat
 * ({@see KnownReferences}), každé jen jako odkaz svého druhu.
 *
 * Do kontextu jde celý potvrzený ceník a všichni lidé se jménem (bez sloučených, #1113), bez stropu (zakladatel k #25:
 * „neco orezavat mi neprijde dobre“); velká firma tím přesáhne velikost vrstvy 4 z návrhu §1.6.
 * Nepotvrzená položka do kontextu nejde: počítat se z ní nesmí (CONTEXT: Ceník). Cena je k vyslovení
 * ({@see PriceListItem::spokenUnitPrice()}, „350 Kč/m²“); model ji vrací jako číslo v téže jednotce (`MoneyInput`, #2059).
 * TODO(#527): hledání v ceníku a mezi lidmi pro velké firmy.
 */
final readonly class DictationContext
{
    public function __construct(private AssistantPersonas $personas) {}

    /** @return array{string, KnownReferences} kontext pro model a id v něm */
    public function of(string $companyId): array
    {
        [$name, $people, $items] = CompanyContext::run($companyId, fn () => [
            Company::current()->name,
            PersonMerge::withoutMerged(Person::query())->whereNotNull('display_name')->orderByDesc('updated_at')->orderBy('id')
                ->get(['id', 'display_name'])->map(fn (Person $person) => ['person_id' => $person->id, 'name' => $person->display_name])->all(),
            PriceListItem::confirmed()->orderByDesc('updated_at')->orderBy('id')
                ->get(['id', 'name', 'unit', 'unit_price', 'currency'])->map(fn (PriceListItem $item) => ['item_id' => $item->id, 'name' => $item->name, 'unit' => $item->unit->value, 'unit_price' => $item->spokenUnitPrice()])->all(),
        ]);
        $context = ['people' => $people, 'price_list' => $items];

        return [
            implode("\n\n", [
                ...CompanyLine::lines($name),
                PersonaBrief::of($this->persona($companyId)),
                "Kontext firmy:\n".json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]),
            new KnownReferences([
                PersonValue::NAME => array_column($people, 'person_id'),
                ItemValue::NAME => array_column($items, 'item_id'),
            ]),
        ];
    }

    /** Persona oslovuje člena, který diktuje (uživatel z kontextu), jinak vlastníka firmy (#1646). */
    private function persona(string $companyId): AssistantPersona
    {
        $persona = $this->personas->of($companyId);
        $address = CompanyContext::run($companyId, fn () => Membership::addressOf(UserContext::current()));

        return $address === null ? $persona : $persona->addressing($address);
    }
}
