<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Tools\ReplyCustomer\Check\ClaimCheck;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKind;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\HandsOff;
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
 * TODO(#215): šablonu vybírá kód; model si ji zvolí (`template_id`), až budou `MessageTemplates`.
 * TODO(#273): `quote_id` je zatím vždy `null`, nabídky ještě nejsou.
 */
final readonly class HandoffClaim implements ClaimKind, Free, HandsOff
{
    public const string NAME = 'handoff';

    /** Co Bára zákazníkovi řekne vedle jiné odpovědi; první osoba je bez rodu a nic nepřiznává. */
    private const array PHRASES = [
        'discount' => 'na slevu se zeptám řemeslníka',
        'complaint' => 'reklamaci předám řemeslníkovi',
        'work_date' => 'na termín práce se zeptám řemeslníka',
        'other' => 'na to se zeptám řemeslníka',
    ];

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
                'description' => 'O co jde: discount (sleva), complaint (reklamace), work_date (termín práce, který nejde domluvit přes volné časy), other (cokoli jiného, o čem musí rozhodnout řemeslník).',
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

    /** Téma hlídá strict schéma; u samotného předání se fráze nepoužije, text nikam nejde. */
    public function phrase(array $claim, ScriptContent $script): ?string
    {
        $topic = $claim['topic_kind'] ?? null;

        return is_string($topic) ? self::PHRASES[$topic] ?? null : null;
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
