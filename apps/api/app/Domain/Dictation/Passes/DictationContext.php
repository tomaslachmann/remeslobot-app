<?php

namespace App\Domain\Dictation\Passes;

use App\Domain\Crystallization\References\KnownReferences;
use App\Domain\People\Person;
use App\Support\Tenancy\CompanyContext;

/**
 * Kontext firmy pro okno diktátu (vrstva 4, návrh §3.2): lidé s `person_id` a položky ceníku
 * s `item_id`. Co okno modelu pošle, to jsou zároveň jediná id, na která smí hodnota odkazovat
 * ({@see KnownReferences}).
 *
 * Vrstva 4 nese ceník a lidi nejvýš do 2 500 tokenů (návrh §1.6); do té doby, než je vybere
 * scénář, jde do kontextu nejvýš {@see self::PEOPLE} lidí, naposledy změnění napřed (moje volba).
 * TODO(#28): nad limit jen lidé a položky relevantní k diktátu podle scénáře.
 * TODO(#25): potvrzené položky ceníku s `item_id`, jednotkou a cenou; ceník zatím není.
 */
final class DictationContext
{
    /** Kolik lidí nejvýš jde do kontextu (≈ 12 tokenů na člověka, tedy pod 2 500 tokenů). */
    public const int PEOPLE = 200;

    /** @return array{string, KnownReferences} kontext jako JSON pro model a id v něm */
    public static function of(string $companyId): array
    {
        $people = CompanyContext::run($companyId, fn () => Person::query()
            ->whereNotNull('display_name')
            ->orderByDesc('updated_at')->orderBy('id')
            ->limit(self::PEOPLE)
            ->get(['id', 'display_name'])
            ->map(fn (Person $person) => ['person_id' => $person->id, 'name' => $person->display_name])
            ->all());
        $context = ['people' => $people, 'price_list' => []];

        return [
            "Kontext firmy:\n".json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            new KnownReferences(array_column($people, 'person_id')),
        ];
    }
}
