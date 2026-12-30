<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Sources\TurnSource;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKind;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\GuidesRetry;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\Topics\CustomerTopic;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\Topics\HandoffTopic;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\Topics\HandoffTopics;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\HandsOff;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Quote\QuoteClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;
use App\Domain\Assistant\TurnHandoff;
use App\Domain\Proposals\Types\Question\Contents\Handoff\HandoffContent;
use App\Domain\Quotes\Discount\Discount;
use App\Domain\Quotes\Discount\Discounts;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Units\Money\MoneyInput;
use App\Support\Tenancy\CompanyContext;

/**
 * Tvrzení `handoff` (návrh §2.2, #629): o tomhle musí rozhodnout řemeslník, Bára mu to předá a nic
 * neslíbí. Zákazník dostane šablonu předání, řemeslník jednu otázku s tématem a slevou, kterou
 * zákazník chce. Sleva tak jde k řemeslníkovi vždycky, i s povolenou oblastí (zakladatel 3. 11. 2026:
 * „Slevy budou chtit vzdy potvrzeni uzivatele rekl bych“): tvrzení žádnou slevu neposkytuje ani
 * neslibuje, proto je třída rizika volná a na povolení oblasti se brána vůbec nezeptá.
 *
 * Samotné předání: text modelu k zákazníkovi nejde a kontrolu neprochází. Vedle jiných tvrzení odpověď, která odejde
 * hned, jde dál svou cestou a kód do ní doplní větu, že se řemeslníka zeptá, takže na ni nemůže zapomenout; odpověď,
 * která by šla na kartu, se předá jen otázkou (zakladatel 13. 12. 2026: „Jedna karta na zprávu (Doporučeno)“, #1990).
 * Pro kontrolu je tvrzení otázkou řemeslníkovi: dokládá jen, že se ptá, slevu nepodpírá.
 *
 * Sleva mimo rozsah se bere jako neřečená částka a téma zůstává. Bez šablony tvrzení oporu nemá
 * a tah skončí obyčejným předáním.
 *
 * Po odpovědi řemeslníka už není co předávat (#830): v navazujícím tahu tvrzení neplatí a Bára dostane
 * další pokus. Když tah řemeslníkovi otázku už položil, jestli stačí, říká modul tématu (dnes jen „něco jiného“
 * bez slevy): sleva, reklamace a termín práce se u něj musí objevit, kód otázku tahu číst neumí (ADR 0041).
 *
 * Šablonu předání vybírá kód ({@see HandoffTemplate} přes `MessageTemplates`) podle situace, model ji v
 * `reply_customer` nevolí ani neovlivní (zakladatel 21. 11. 2026 v #227: „Vybírá kód, jako dnes (Recommended)“).
 *
 * `quote_id` (#634) říká, které nabídky se věc týká (třeba sleva z nabídky), aby ji řemeslník viděl u otázky.
 * Platí jen nabídka tohoto zákazníka, která už odešla ({@see QuoteClaim::shownTo()}); cizí, neodeslaná nebo
 * vymyšlená se bere jako neřečená a téma zůstává, stejně jako sleva mimo rozsah (moje volba k #634).
 * Jiná nabídka než u čekající karty je jiná věc a založí novou kartu ({@see TurnHandoff::waiting()}).
 *
 * Podle tématu se tvrzení nevětví (#64): frázi pro zákazníka, to, jestli smí ven i text Báry, a volby řemeslníka
 * (u slevy z nabídky částky po slevě) i to, jestli stačí už položená otázka, dává modul tématu ({@see HandoffTopics}).
 */
final readonly class HandoffClaim implements ClaimKind, Free, GuidesRetry, HandsOff
{
    public const string NAME = 'handoff';

    /** Řemeslník už odpověděl; Bára to zákazníkovi řekne sama. */
    private const string ALREADY_ANSWERED = 'Řemeslník už odpověděl, tak mu to znovu nepředávej, nic neodešlo. Řekni zákazníkovi vlastními slovy, co z odpovědi řemeslníka platí. Když ti v ní něco chybí, zeptej se řemeslníka přes ask_tradesman. Když řemeslník nechce, aby se zákazníkovi psalo, zavolej skip_customer_reply.';

    /** Popis pole `requested_discount_bp`; tentýž údaj s týmž rozsahem nese otázka `ask_tradesman` (#1819). TODO(#746): bez evalu. */
    public const string DISCOUNT_DESCRIPTION = 'Kolik slevy zákazník chce, v setinách procenta (20 % = 2000), ať to řemeslník vidí přesně. Když procenta neřekl, 0.';

    /** Popis pole `requested_discount_amount`; tentýž údaj nese otázka `ask_tradesman` (#2444). TODO(#746): bez evalu. */
    public const string AMOUNT_DESCRIPTION = 'Kolik slevy zákazník chce, když ji řekl v penězích („sleva pět stovek“ → 500), ať to řemeslník vidí přesně. Jen částka, o kterou má cena klesnout, ne cena po slevě. Když částku neřekl, 0. Nikdy obojí najednou s procenty.';

    /** Popis pole `quote_id`; tentýž údaj s týmž ověřením nese otázka `ask_tradesman` (#1819). */
    public const string QUOTE_DESCRIPTION = 'id odeslané nabídky tohoto zákazníka, které se věc týká, třeba sleva z nabídky. Když se žádné nabídky netýká, null.';

    public function __construct(private QuoteClaim $quotes, private HandoffTopics $topics) {}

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
                'description' => 'O co jde: discount (sleva), complaint (reklamace), work_date (nový termín práce, který nejde domluvit přes volné časy; už domluvený je v záznamu zakázky), '
                    .'payment (zákazník mluví o úhradě faktury, kterou ještě nemá zaplacenou: že už zaplatil, kdy zaplatí, že pošle jen část; jestli je to pravda a co s tím, rozhodne řemeslník, ty platbu nepotvrzuj), '
                    .'other (cokoli jiného, o čem musí rozhodnout řemeslník). '
                    .'Za {claim:n} se doplní celá část věty i s věcí a jménem řemeslníka: discount „na slevu se zeptám pana Hájka“, complaint „reklamaci předám panu Hájkovi“, work_date „na termín práce se zeptám pana Hájka“, payment „o platbě dám vědět panu Hájkovi“, other „na to se zeptám pana Hájka“. Věc ani jméno kolem {claim:n} nepiš, třeba „Vyjde to orientačně {claim:1}, {claim:2}.“',
            ],
            'requested_discount_bp' => [
                'type' => 'integer',
                'description' => self::DISCOUNT_DESCRIPTION.' Slevu neslibuj ani neodmítej.',
            ],
            'requested_discount_amount' => MoneyInput::schema(self::AMOUNT_DESCRIPTION),
            'quote_id' => [
                'type' => ['string', 'null'],
                'description' => self::QUOTE_DESCRIPTION,
            ],
        ]);
    }

    public function support(array $claim, ScriptContent $script): ?array
    {
        $template = $script->template(HandoffTemplate::NAME);
        if ($template === null) {
            return null;
        }
        $quote = $this->quotes->shownTo($claim, $script);

        return ['kind' => ClaimCheck::TRADESMAN_QUESTION, 'template_id' => $template->id, 'content' => ['topic_kind' => $claim['topic_kind'], ...($quote === null ? [] : ['quote_id' => $quote->id])], 'customer_id' => $script->personId];
    }

    /**
     * Fráze modulu tématu ({@see HandoffTopic::phrase()}); téma hlídá strict schéma. U samotného předání se
     * fráze nepoužije, text nikam nejde. Jméno je ze scénáře: schválená karta ho skládá znovu nad aktuálním
     * scénářem, takže když se mezitím změní tvary jména, text se liší a karta neodejde
     * ({@see ReplyClaims::refusal()}, `CHANGED`).
     */
    public function phrase(array $claim, ScriptContent $script): ?string
    {
        $phrase = $this->topicOf($claim)?->phrase();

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
        return $this->topicOf($claim)?->questionSuffices(self::discount($claim)) ?? false;
    }

    /**
     * Nabídku ověřila opora ({@see support()}) nad daty firmy; z tvrzení modelu se sama nebere. Pole navíc
     * (volby s částkou) dá modul tématu ({@see HandoffTopic::questionFields()}); téma, které potřebuje zákazníka
     * ({@see CustomerTopic}), ho dostane ze scénáře tahu.
     */
    public function topic(array $claim, array $support): array
    {
        $content = is_array($support['content'] ?? null) ? $support['content'] : [];
        $discount = self::discount($claim);
        $quote = is_string($content['quote_id'] ?? null) ? $content['quote_id'] : null;
        $topic = $this->topicOf($claim);
        $customer = $support['customer_id'] ?? null;

        return [
            'topic_kind' => $claim['topic_kind'],
            'requested_discount_bp' => null,
            ...Discounts::data($discount, Discounts::REQUESTED),
            'quote_id' => $quote,
            ...($topic?->questionFields($discount, $quote) ?? []),
            ...($topic instanceof CustomerTopic && is_string($customer) ? $topic->customerFields($customer) : []),
        ];
    }

    /**
     * Sleva a nabídka ze vstupu `ask_tradesman` jako pole obsahu otázky (volby s částkou otázka větou nenese): nabídku ověří
     * {@see QuoteClaim::shownTo()} pro zákazníka místnosti tahu a verzi dá modul tématu, stejně jako u tvrzení. Neřečené
     * nebo neověřené pole chybí. Ověření ze scénáře čte jen zákazníka, ceny ani texty se kvůli otázce neskládají.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function requestOf(array $input, AssistantTurn $turn): array
    {
        return CompanyContext::run($turn->companyId, function () use ($input, $turn): array {
            $quote = isset($input['quote_id'])
                ? $this->quotes->shownTo($input, new ScriptContent([], [], [], [], [], RoomCustomer::of($turn->subjectId)))
                : null;
            $topic = $this->topic(['topic_kind' => null, ...$input], $quote === null ? [] : ['content' => ['quote_id' => $quote->id]]);

            return array_filter(array_intersect_key($topic, [...array_fill_keys(Discounts::fields(Discounts::REQUESTED), true), 'quote_id' => true, 'quote_revision_id' => true]), fn (mixed $value): bool => $value !== null);
        });
    }

    /** Téma, které registr nezná, text Báry nepustí: bezpečnější je jen šablona. */
    public function withholdsReply(array $claim): bool
    {
        return $this->topicOf($claim)?->withholdsReply() ?? true;
    }

    /**
     * Modul tématu tvrzení; `null` u tématu, které registr nezná (strict schéma ho nepustí).
     *
     * @param  array<string, mixed>  $claim
     */
    private function topicOf(array $claim): ?HandoffTopic
    {
        $topic = $claim['topic_kind'] ?? null;

        return is_string($topic) ? $this->topics->find($topic) : null;
    }

    /**
     * Sleva, kterou zákazník chce, z tvrzení nebo ze vstupu `ask_tradesman` ({@see self::requestOf()}); mimo rozsah se bere jako neřečená,
     * stejně jako procenta a koruny najednou. Částku posílá model v korunách, dál jde v haléřích.
     *
     * @param  array<string, mixed>  $claim
     */
    private static function discount(array $claim): ?Discount
    {
        $said = ['requested_discount_bp' => $claim['requested_discount_bp'] ?? null, 'requested_discount_amount' => MoneyInput::minorUnits($claim['requested_discount_amount'] ?? null)];

        // Nula je „neřekl“: obě pole jsou v nástroji povinná.
        return Discounts::of(array_filter($said), Discounts::REQUESTED);
    }
}
