<?php

namespace App\Domain\Push\Categories;

use App\Domain\Proposals\OpenProposal;
use App\Domain\Push\PushServiceProvider;
use App\Support\Registry\Named;

/**
 * Kategorie oznámení podle druhu návrhu: věta, kterou push řekne, a akce, které nabídne. Modul v podsložce
 * `Categories/<Druh>` registrovaný pod {@see PushServiceProvider::CATEGORIES} se jménem druhu návrhu;
 * každý druh návrhu ho musí mít. Jádro se podle druhu nevětví. Jméno kategorie na zařízení je jméno druhu.
 *
 * TODO(#20): nativní registrace kategorií a vykreslení akcí v telefonu; server posílá jen jejich id a text.
 */
interface PushCategory extends Named
{
    /** Věta pushe jako v aplikaci; jméno zákazníka nese titulek, ne věta. */
    public function text(OpenProposal $open): string;

    /**
     * Akce pod oznámením jednoho návrhu.
     *
     * @return list<array{id: string, title: string}>
     */
    public function actions(OpenProposal $open): array;
}
