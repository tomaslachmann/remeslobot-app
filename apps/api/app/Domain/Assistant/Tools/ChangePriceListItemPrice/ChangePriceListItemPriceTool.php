<?php

namespace App\Domain\Assistant\Tools\ChangePriceListItemPrice;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\Dossier\Observations\SaidPrices\SaidPrices;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CardAnswerHints\CardAnswerHints;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Drawer\Records\PriceList\PriceListRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemOrigin;
use App\Domain\PriceList\PriceListItemState;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\ChangePriceListItemPrice\ChangePriceListItemPriceCommand;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Units\Money\MoneyInput;

/**
 * Změna ceny položky ceníku z věty řemeslníka `change_price_list_item_price(price_list_item_id, unit_price)` (#1551,
 * story #524): „vinyl už beru za 380“. Bára pošle položku z výsledku hledání a novou cenu za jednotku; kód ověří
 * potvrzenou položku firmy a cenu jinou než dnešní a založí kartu „Změnit v ceníku…?“ existujícím příkazem
 * {@see ChangePriceListItemPriceCommand} s původem `conversation`. Karta má podpis vždy, i s povolenou oblastí
 * (zakladatel 25. 11. 2026: „Vždy kartou s Face ID“); do souhlasu platí stará cena všude, protože se nic nezapíše.
 *
 * Jednotka a sazba se nemění: jiná jednotka je jiná položka (`add_price_list_item`). Nová karta téže položky nahradí
 * čekající (`$replacing = ['item_id']`); totéž volání znovu nechá stejnou čekající kartu. Kterou z víc podobných
 * položek řemeslník myslí, se Bára doptá sama (popis nástroje), kód jen odmítne položku, kterou nenajde. V režimu
 * řemeslník a při myšlení Hlídače, kterému opakovanou řečenou cenu ukáže postřeh {@see SaidPrices} (#1224); karta je táž.
 *
 * TODO(#746): případ v eval sadě (změna ceny větou, dvě podobné položky, stejná cena).
 */
final readonly class ChangePriceListItemPriceTool implements TurnTool
{
    public const string NAME = 'change_price_list_item_price';

    public const string NOT_CHANGED = 'Cena v ceníku se nezměnila: ';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NOT_FOUND = 'tuhle položku v ceníku firmy nemám. Najdi ji přes search_records (druh price_list) a pošli její ID; když jich je víc, zeptej se řemeslníka, kterou myslí.';

    /** TODO(#746): změna textu pro model bez evalu. TODO(#525): nabídnout opravu nepotvrzené položky, až bude nástroj. */
    public const string UNCONFIRMED = 'položka „%s“ ještě není v ceníku potvrzená (čeká za %s), cenu jí tímhle nezměním. Řekni to řemeslníkovi.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string SAME_PRICE = 'položka „%s“ už v ceníku za %s je. Řekni řemeslníkovi, že to tak už je.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string WITHDRAWN = 'Cena v ceníku se nemění: položka „%s“ už v ceníku za %s je. Čekající kartu se změnou její ceny jsem stáhla, ať ji řemeslník omylem neschválí; řekni mu, že cena zůstává, a nic dalšího nenavrhuj.';

    private const string FAILED = 'Návrh nešel založit';

    /** Nová karta nahradí čekající kartu téže položky. */
    private const array REPLACING = ['item_id'];

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Navrhne novou cenu za jednotku u potvrzené položky ceníku firmy, když ti ji řemeslník výslovně řekl. '
        .'Platit začne až po jeho souhlasu s kartou „Změnit v ceníku?“; do té doby platí stará cena. '.CardAnswerHints::IN_PHONE_SIGNED.' '
        .'Při myšlení ji navrhni i bez jeho věty, když ve složce vidíš, že na fakturách opakovaně říká jinou cenu položky, než je v ceníku (`observations.said_prices`). '
        .'Ceny patří do ceníku, ne do paměti: cenu si přes remember nezapisuj. '
        .'Položku najdi přes search_records (druh price_list) a pošli její ID; když sedí víc položek (třeba stejná věc v m² a v m), zeptej se, kterou myslí. '
        .'Jednotku ani sazbu DPH nástroj nemění: když řekl cenu za jinou jednotku, než má položka, je to jiná položka (add_price_list_item).';

    public function __construct(private CommandCards $cards, private ChangePriceListItemPriceCommand $change) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'price_list_item_id' => ['type' => 'string', 'description' => 'ID nebo adresa položky ceníku (price_list/…) z výsledku hledání.'],
                'unit_price' => MoneyInput::schema('Nová cena za jednotku položky, jak ji řemeslník řekl.'),
            ],
            'required' => ['price_list_item_id', 'unit_price'],
        ], StrictSchema::JSON_FLAGS));
    }

    public function riskType(): string
    {
        // Nástroj jen zakládá kartu; cenu mění až příkaz po souhlasu s podpisem.
        return RaiseProposal::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return null;
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Tradesman, AssistantMode::Watcher];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $given = is_string($call->input['price_list_item_id'] ?? null) ? $call->input['price_list_item_id'] : '';
        $id = RecordAddress::idOf($given, PriceListRecordKind::NAME);
        $price = MoneyInput::minorUnits($call->input['unit_price'] ?? null);
        if ($price === null) {
            return ToolOutcome::error(self::NOT_CHANGED.MoneyInput::INVALID);
        }

        // Cena se vrátila na tu v ceníku: čekající karta téže položky s jinou cenou by šla omylem podepsat, stáhne se
        // po složení karty (review #1835 S1, stejně jako `propose_trade_and_region`).
        $withdraw = null;
        $withdrawn = '';
        $outcome = $this->cards->raise($call, $run, function () use ($id, $price, $run, &$withdraw, &$withdrawn): Deferral|ToolOutcome {
            return $this->proposal($id, $price, $run, $withdraw, $withdrawn);
        }, self::FAILED, self::REPLACING, cardInResult: true);

        return $this->cards->withdrawn($run, $withdraw, $withdrawn) ?? $outcome;
    }

    /**
     * Karta „Změnit v ceníku…?“ k potvrzené položce firmy, nebo proč nevznikla. Volá se ve firmě tahu. Při stejné ceně
     * zapíše do `$withdraw` čekající kartu téže položky ke stažení a do `$withdrawn` větu pro model.
     */
    private function proposal(?string $id, int $price, ToolRun $run, ?string &$withdraw, string &$withdrawn): Deferral|ToolOutcome
    {
        $item = $id === null ? null : PriceListItem::query()->find($id);
        if ($item === null) {
            return ToolOutcome::error(self::NOT_CHANGED.self::NOT_FOUND);
        }
        if ($item->state === PriceListItemState::Unconfirmed) {
            return ToolOutcome::error(self::NOT_CHANGED.sprintf(self::UNCONFIRMED, $item->name, $item->spokenUnitPrice()));
        }
        $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
        $input = ['item_id' => $item->id, 'expected_version' => $item->version, 'unit_price' => $price, 'origin' => PriceListItemOrigin::Conversation->value];
        try {
            $this->change->validate($input, $subject);
        } catch (Rejection $rejection) {
            if ($rejection->reasonCode !== 'price_unchanged') {
                return ToolOutcome::error(self::NOT_CHANGED.$rejection->getMessage());
            }
            $withdraw = CommandCards::pending($subject, ChangePriceListItemPriceCommand::NAME, ['item_id' => [$item->id]])->last()?->id;
            $withdrawn = sprintf(self::WITHDRAWN, $item->name, $item->spokenUnitPrice());

            return ToolOutcome::error(self::NOT_CHANGED.sprintf(self::SAME_PRICE, $item->name, $item->spokenUnitPrice()));
        }

        return new Deferral($subject, (string) $this->change->text($input), new CommandCall(ChangePriceListItemPriceCommand::NAME, $input));
    }
}
