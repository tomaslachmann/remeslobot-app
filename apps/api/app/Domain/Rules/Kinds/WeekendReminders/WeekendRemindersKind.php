<?php

namespace App\Domain\Rules\Kinds\WeekendReminders;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Rooms\Outbound\HeldMessages;
use App\Domain\Rooms\Outbound\Settings\OutboundSettingsLock;
use App\Domain\Rooms\Outbound\Settings\SetWeekendReminders;
use App\Domain\Rules\Kinds\ComposesSentence;
use App\Domain\Rules\Kinds\DefaultsInCode;
use App\Domain\Rules\Kinds\FollowsAgreementChange;
use App\Domain\Rules\Kinds\LocksBeforeAgreement;
use App\Domain\Rules\Scopes\Company\CompanyScopeType;

/**
 * Připomínky termínů o víkendu, který řemeslník v okně zpráv výslovně zakázal (ADR 0044, druh vynucený kódem; #1619).
 * Zakladatel 3. 11. 2026: „jestli vyslovne zakazal, tak se ho zeptame jestli to plati i na tyhle veci atd. privilegia
 * davame vpodstate na vse“. Parametr `allowed`: `true` = připomínky smí i tehdy, `false` = zákaz platí i pro ně. Bez dohody
 * řemeslník ještě neodpověděl: připomínka neodejde a Bára se zeptá ({@see self::withoutAgreement()}).
 *
 * Dohodu zapisuje jen odpověď řemeslníka na otázku ({@see SetWeekendReminders}), čte ji {@see WeekendRemindersRules}. Je to
 * vlastní druh, ne parametr okna zpráv: změna okna by jinak odpověď zahodila. Zápis drží výhradní zámek nastavení odchozích
 * zpráv jako okno, takže změna nepřehlédne připomínku zdrženou souběžně.
 */
final readonly class WeekendRemindersKind implements ComposesSentence, DefaultsInCode, FollowsAgreementChange, LocksBeforeAgreement
{
    public const string NAME = 'weekend_reminders';

    public const string ALLOWED = 'allowed';

    public function name(): string
    {
        return self::NAME;
    }

    public function enforced(): bool
    {
        return true;
    }

    public function scopeTypes(): array
    {
        return [CompanyScopeType::NAME];
    }

    public function params(array $params): array
    {
        if (array_keys($params) !== [self::ALLOWED] || ! is_bool($params[self::ALLOWED])) {
            throw new Rejection('invalid_rule_params', 'Dohoda o připomínkách o víkendu potřebuje jen `allowed` (ano/ne).');
        }

        return [self::ALLOWED => $params[self::ALLOWED]];
    }

    /** Slova otázky, na kterou řemeslník odpověděl (`WeekendRemindersContent::QUESTION`). */
    public function sentence(array $params): string
    {
        return ($params[self::ALLOWED] ?? null) === true
            ? 'Připomínky termínů zákazníkům smí chodit i o víkendu.'
            : 'Zákaz víkendu platí i pro připomínky termínů.';
    }

    public function fallback(): ?string
    {
        return null;
    }

    /** Bez dohody se Bára zeptá, až zákaz víkendu připomínku zdrží. */
    public function withoutAgreement(): ?string
    {
        return null;
    }

    /** Odpověď je jedna pro celou firmu. */
    public function stacks(): bool
    {
        return false;
    }

    /**
     * Popis druhu pro katalog `propose_rule`, který ale tenhle druh nenabízí (není `ParamsFromSentence`): vzniká odpovědí na
     * otázku. Text proto nikdo nečte; rozhraní druhu ho vyžaduje.
     */
    public function guide(): string
    {
        return 'Jestli připomínky termínů smí chodit i o víkendu, který řemeslník v okně zpráv výslovně zakázal.';
    }

    public function lockBeforeAgreement(ActionContext $context): void
    {
        OutboundSettingsLock::exclusive($context);
    }

    /**
     * Zdržené zprávy s víkendovým oknem posoudí znovu převzetí: po „smí“ připomínka, kvůli které se Bára ptala, odejde
     * ještě ve své platnosti (zakladatel 3. 11. 2026: „Hned při zdržení (Doporučeno)“), po ukončení se na ni Bára zeptá
     * znovu, jak karta ukončení slíbila (zakladatel 27. 12. 2026: „Zeptat se znovu (Recommended)“).
     */
    public function agreementChanged(ActionContext $context): void
    {
        HeldMessages::releaseWeekends($context);
    }
}
