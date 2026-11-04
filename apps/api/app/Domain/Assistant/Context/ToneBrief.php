<?php

namespace App\Domain\Assistant\Context;

use App\Domain\Rules\Kinds\Tone\ToneKind;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleSource;
use App\Domain\Rules\RuleTarget;
use App\Domain\Rules\Scopes\Person\PersonScopeType;
use LogicException;

/**
 * Tón a oslovení zákazníka v kontextu tahu (#408, vize-v4:198): dohoda řemeslníka druhu
 * {@see ToneKind} jako data se zdrojem, ne věta natvrdo v instrukcích režimu. Tón firmy (dohoda
 * na firmu, bez ní výchozí vykání) jde do vrstvy 4, dohoda pro člověka subjektu, která tón firmy
 * přebije, do vrstvy 5 (zakladatel 4. 11. 2026: „Firma i člověk“). Vrstvy 1–3, a tedy verze
 * agenta, na tónu firmy nezávisí. Čte ve firmě z `CompanyContext::run()` volajícího.
 *
 * TODO(#30): eval s dohodou „tykám“ (parťák zákazníkovi tyká) jako případ `kind: turn` se seedem
 * dohody o tónu (rozhodnutí manažera v #408).
 */
final readonly class ToneBrief
{
    public const string HEADING = 'Tón k zákazníkovi';

    public function __construct(private RulesInEffect $rules) {}

    /** Vrstva 4: tón firmy, který platí pro každého zákazníka bez vlastní dohody. */
    public function company(): string
    {
        $tone = $this->rules->of(ToneKind::NAME, new RuleTarget) ?? throw new LogicException('Druh tone nemá výchozí větu.');

        return self::HEADING.' ('.self::source($tone)."): {$tone->sentence}";
    }

    /** Vrstva 5: dohoda o tónu jen pro člověka subjektu; `null`, když pro něj platí tón firmy. */
    public function person(?string $personId): ?string
    {
        $tone = $personId === null ? null : $this->rules->of(ToneKind::NAME, new RuleTarget($personId));

        return $tone?->scopeType === PersonScopeType::NAME
            ? self::HEADING.' v tomto rozhovoru ('.self::source($tone)." jen pro tohoto člověka, přebije tón firmy): {$tone->sentence}"
            : null;
    }

    private static function source(RuleInEffect $tone): string
    {
        return match ($tone->source) {
            RuleSource::Agreement => 'dohoda řemeslníka',
            RuleSource::Default => 'výchozí, bez dohody',
        };
    }
}
