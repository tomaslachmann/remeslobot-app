<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Sources\TurnSource;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKind;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\GuidesRetry;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\HandsOff;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;
use App\Domain\People\Names\NameCase;
use App\Domain\Proposals\Types\Question\Contents\Handoff\HandoffContent;

/**
 * Tvrzení `handoff` (návrh §2.2, #629): o tomhle musí rozhodnout řemeslník, Bára mu to předá a nic
 * neslíbí. Zákazník dostane šablonu předání, řemeslník jednu otázku s tématem a slevou, kterou
 * zákazník chce. Sleva tak jde k řemeslníkovi vždycky, i s povolenou oblastí (zakladatel 3. 11. 2026:
 * „Slevy budou chtit vzdy potvrzeni uzivatele rekl bych“): tvrzení žádnou slevu neposkytuje ani
 * neslibuje, proto je třída rizika volná a na povolení oblasti se brána vůbec nezeptá.
 *
 * Samotné předání: text modelu k zákazníkovi nejde a kontrolu neprochází. Vedle jiných tvrzení (cena)
 * to Bára rozdělí jako člověk (zakladatel 8. 11. 2026: „Cena na kartu, sleva otazkou (Recommended)“):
 * odpověď jde dál svou cestou a kód do ní doplní větu, že se řemeslníka zeptá, takže na ni nemůže
 * zapomenout. Pro kontrolu je tvrzení otázkou řemeslníkovi: dokládá jen, že se ptá, slevu nepodpírá.
 *
 * Sleva mimo rozsah se bere jako neřečená částka a téma zůstává. Bez šablony tvrzení oporu nemá
 * a tah skončí obyčejným předáním.
 *
 * Po odpovědi řemeslníka už není co předávat (#830): v navazujícím tahu tvrzení neplatí a Bára dostane
 * další pokus. Když tah řemeslníkovi otázku už položil, druhá karta nevznikne jen u tématu „něco jiného“
 * bez slevy: sleva, reklamace a termín práce se u něj musí objevit, kód otázku tahu číst neumí (ADR 0041).
 *
 * TODO(#227): šablonu předání vybírá kód ({@see HandoffTemplate} přes `MessageTemplates`). Jestli si ji má
 * v `reply_customer` volit model (`template_id`, návrh §2.2), je otevřená otázka: mění to chování vůči
 * zákazníkovi a zakladatel to nerozhodl (#215).
 * TODO(#273): `quote_id` je zatím vždy `null`, nabídky ještě nejsou.
 */
final readonly class HandoffClaim implements ClaimKind, Free, GuidesRetry, HandsOff
{
    public const string NAME = 'handoff';

    /**
     * Co Bára zákazníkovi řekne vedle jiné odpovědi; první osoba je bez rodu a nic nepřiznává. `%s` je
     * zastupovaný člen v pádě u fráze („pana Hájka“, „panu Hájkovi“, #1061), bez něj „řemeslník“ jako dosud.
     *
     * @var array<string, array{string, NameCase}>
     */
    private const array PHRASES = [
        'discount' => ['na slevu se zeptám %s', NameCase::Genitive],
        'complaint' => ['reklamaci předám %s', NameCase::Dative],
        'work_date' => ['na termín práce se zeptám %s', NameCase::Genitive],
        'other' => ['na to se zeptám %s', NameCase::Genitive],
    ];

    /** Řemeslník už odpověděl; Bára to zákazníkovi řekne sama. */
    private const string ALREADY_ANSWERED = 'Řemeslník už odpověděl, tak mu to znovu nepředávej, nic neodešlo. Řekni zákazníkovi vlastními slovy, co z odpovědi řemeslníka platí. Když ti v ní něco chybí, zeptej se řemeslníka přes ask_tradesman. Když řemeslník nechce, aby se zákazníkovi psalo, zavolej skip_customer_reply.';

    public function name(): string
    {
        return self::NAME;
    }

    public function schema(): array
    {
        return StrictSchema::object([
            'kind' => ['type' => 'string', 'enum' => [self::NAME]],
            'topic_kind' => [
                'type' => 'string',
                'enum' => HandoffContent::TOPICS,
                'description' => 'O co jde: discount (sleva), complaint (reklamace), work_date (termín práce, který nejde domluvit přes volné časy), other (cokoli jiného, o čem musí rozhodnout řemeslník). '
                    .'Za {claim:n} se doplní celá část věty i s věcí a jménem řemeslníka: discount „na slevu se zeptám pana Hájka“, complaint „reklamaci předám panu Hájkovi“, work_date „na termín práce se zeptám pana Hájka“, other „na to se zeptám pana Hájka“. Věc ani jméno kolem {claim:n} nepiš, třeba „Vyjde to orientačně {claim:1}, {claim:2}.“',
            ],
            'requested_discount_bp' => [
                'type' => ['integer', 'null'],
                'description' => 'Kolik slevy zákazník chce, v setinách procenta (20 % = 2000), ať to řemeslník vidí přesně. Když žádnou částku neřekl, null. Slevu neslibuj ani neodmítej.',
            ],
        ]);
    }

    public function support(array $claim, ScriptContent $script): ?array
    {
        $template = $script->template(HandoffTemplate::NAME);

        return $template === null ? null : ['kind' => ClaimCheck::TRADESMAN_QUESTION, 'template_id' => $template->id, 'content' => ['topic_kind' => $claim['topic_kind']]];
    }

    /**
     * Téma hlídá strict schéma; u samotného předání se fráze nepoužije, text nikam nejde. Jméno je ze
     * scénáře: schválená karta ho skládá znovu nad aktuálním scénářem, takže když se mezitím změní tvary
     * jména, text se liší a karta neodejde ({@see ReplyClaims::refusal()}, `CHANGED`).
     */
    public function phrase(array $claim, ScriptContent $script): ?string
    {
        $topic = $claim['topic_kind'] ?? null;
        $phrase = is_string($topic) ? self::PHRASES[$topic] ?? null : null;

        return $phrase === null ? null : sprintf($phrase[0], $script->principal()->in($phrase[1]));
    }

    /** Volná třída: řemeslníka se Bára zeptat smí vždycky, nic tím neslibuje ani neprovádí. */
    public function riskType(): string
    {
        return self::class;
    }

    public function endsTurnWithoutSupport(): bool
    {
        return true;
    }

    /** Bez šablony rada není: tvrzení oporu nemá a tah skončí obyčejným předáním. */
    public function retryAdvice(array $claim, ScriptContent $script): ?string
    {
        return $script->template(HandoffTemplate::NAME) === null ? null : self::ALREADY_ANSWERED;
    }

    public function appliesIn(TurnSource $source): bool
    {
        return ! $source->followsUp();
    }

    public function questionSuffices(array $claim): bool
    {
        return $claim['topic_kind'] === 'other' && $this->topic($claim)['requested_discount_bp'] === null;
    }

    public function topic(array $claim): array
    {
        $discount = $claim['requested_discount_bp'] ?? null;

        return [
            'topic_kind' => $claim['topic_kind'],
            'requested_discount_bp' => HandoffContent::validDiscount($discount) ? $discount : null,
            'quote_id' => null,
        ];
    }
}
