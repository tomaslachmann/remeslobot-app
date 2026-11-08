<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Script\ScriptContent;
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
 * Text modelu k zákazníkovi nejde a kontrolu neprochází. Bez opory (sleva mimo rozsah, šablona chybí)
 * tah skončí obyčejným předáním bez tématu, další pokus by zákazníkovi nic nepřidal.
 *
 * TODO(#215): šablonu vybírá kód; model si ji zvolí (`template_id`), až budou `MessageTemplates`.
 * TODO(#273): `quote_id` je zatím vždy `null`, nabídky ještě nejsou.
 */
final readonly class HandoffClaim implements ClaimKind, Free, HandsOff
{
    public const string NAME = 'handoff';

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
                'description' => 'O co jde: discount (sleva), complaint (reklamace), work_date (termín práce), other (cokoli jiného, o čem musí rozhodnout řemeslník).',
            ],
            'requested_discount_bp' => [
                'type' => ['integer', 'null'],
                'description' => 'Kolik slevy zákazník chce, v setinách procenta (20 % = 2000), ať to řemeslník vidí přesně. Když žádnou částku neřekl, null. Slevu sama neslibuj ani neodmítej.',
            ],
        ]);
    }

    public function support(array $claim, ScriptContent $script): ?array
    {
        $template = $script->template(HandoffTemplate::NAME);

        // Téma hlídá strict schéma, rozsah slevy ne.
        return $template === null || ! HandoffContent::validDiscount($claim['requested_discount_bp'] ?? null) ? null : ['template_id' => $template->id];
    }

    public function phrase(array $claim, ScriptContent $script): ?string
    {
        return null;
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
        return [
            'topic_kind' => $claim['topic_kind'],
            'requested_discount_bp' => $claim['requested_discount_bp'],
            'quote_id' => null,
        ];
    }
}
