<?php

namespace App\Domain\Assistant\Context;

use App\Domain\Rules\Kinds\Tone\ToneKind;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleSource;
use App\Domain\Rules\RuleTarget;
use App\Domain\Rules\Scopes\Person\PersonScopeType;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Tón a oslovení zákazníka v kontextu tahu (#408, vize-v4 §4.3 „Tón je pravidlo řemeslníka“):
 * dohoda řemeslníka druhu {@see ToneKind} se zdrojem, ne věta natvrdo v instrukcích režimu. Tón
 * firmy (dohoda na firmu, bez ní výchozí vykání) jde do vrstvy 4, dohoda pro člověka subjektu,
 * která tón firmy přebije, do vrstvy 5 (zakladatel 4. 11. 2026: „Firma i člověk“). Vrstvy 1–3,
 * a tedy verze agenta, na tónu firmy nezávisí. Platnost dohod se čte k začátku tahu, stejně jako
 * scénář. Čte ve firmě z `CompanyContext::run()` volajícího.
 *
 * TODO(#30): eval s dohodou „tykám“ (parťák zákazníkovi tyká) jako případ `kind: turn` se seedem
 * dohody o tónu (rozhodnutí manažera v #408).
 */
final readonly class ToneBrief
{
    /** Nadpis řádku s tónem ve vrstvě 4 i 5. */
    public const string HEADING = 'Tón k zákazníkovi';

    /**
     * Pokyn za dohodou firmy: dohoda je věta řemeslníka (často v 1. osobě, „tykám“), parťák z ní
     * potřebuje vědět, co má dělat sám (review #449, zakladatel: Bára je „lidský“ asistent).
     */
    public const string FOLLOW_COMPANY = 'Zákazníkům piš tak, jak to řemeslník chce.';

    /** Pokyn za dohodou pro člověka subjektu, která přebije tón firmy. */
    public const string FOLLOW_PERSON = 'Platí místo tónu firmy: piš mu tak, jak to řemeslník chce.';

    public function __construct(private RulesInEffect $rules) {}

    /** Vrstva 4: tón firmy, který platí pro každého zákazníka bez vlastní dohody. */
    public function company(CarbonImmutable $at): string
    {
        $tone = $this->rules->of(ToneKind::NAME, new RuleTarget, $at) ?? throw new LogicException('Druh tone nemá výchozí větu.');

        $line = self::HEADING.' ('.$tone->source->label().'): '.$tone->source->cite($tone->sentence);

        // Výchozí věta už je pokyn parťákovi; dohoda je věta řemeslníka, pokyn k ní přidáme (review #449).
        return $tone->source === RuleSource::Agreement ? "{$line} ".self::FOLLOW_COMPANY : $line;
    }

    /**
     * Vrstva 5: pokyn řemeslníka o tónu jen pro člověka subjektu; `null`, když pro něj platí tón
     * firmy.
     */
    public function person(?string $personId, CarbonImmutable $at): ?string
    {
        $tone = $personId === null ? null : $this->rules->of(ToneKind::NAME, new RuleTarget($personId), $at);

        return $tone?->scopeType === PersonScopeType::NAME ? self::personal($tone) : null;
    }

    private static function personal(RuleInEffect $tone): string
    {
        return self::HEADING.' v tomto rozhovoru ('.$tone->source->label().' jen pro tohoto člověka): '
            .$tone->source->cite($tone->sentence).' '.self::FOLLOW_PERSON;
    }
}
