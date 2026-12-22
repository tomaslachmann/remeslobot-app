<?php

namespace App\Domain\Assistant\Tools\RetirePriceListItem;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Rejection;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CardAnswerHints\CardAnswerHints;
use App\Domain\Assistant\Tools\ChangePriceListItemPrice\ChangePriceListItemPriceTool;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ReadPriceList\PhotoItemsCard;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Drawer\Records\PriceList\PriceListRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\PriceList\Actions\DiscardPriceListItem;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemState;
use App\Domain\Proposals\Commands\RetirePriceListItem\RetirePriceListItemCommand;
use App\Domain\Proposals\Types\CommandCall;
use App\Support\Tenancy\CompanyContext;

/**
 * Vyřazení položky ceníku z věty řemeslníka `retire_price_list_item(price_list_item_id)` (#525, story #524 UC-5):
 * „Lepení koberců už nedělám, vyhoď to“. Vážný krok má vlastní nástroj (zakladatel 9. 12. 2026, nástroj na entitu:
 * „vážné kroky (odeslat nabídku, vyřadit položku) zvlášť“). Kód založí kartu „Vyřadit z ceníku?“ s Face ID
 * ({@see RetirePriceListItemCommand}, zakladatel 25. 11. 2026); do souhlasu položka platí, zamítnutím zůstane. Nová karta
 * téže položky čekající nahradí, totéž volání znovu nechá stejnou kartu. Jen v režimu řemeslník. Položku, která čeká
 * na kartě fotky (#63), vyřadí hned bez podpisu a kartu nahradí novou verzí bez ní.
 *
 * TODO(#746): případ v eval sadě (vyřazení větou, dvě podobné položky).
 */
final readonly class RetirePriceListItemTool implements TurnTool
{
    public const string NAME = 'retire_price_list_item';

    public const string NOT_RETIRED = 'Položka v ceníku zůstává: ';

    private const string FAILED = 'Návrh nešel založit';

    /** Nová karta nahradí čekající kartu téže položky. */
    private const array REPLACING = ['item_id'];

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Navrhne vyřadit položku z ceníku firmy, když ti řemeslník výslovně řekl, že ji už nedělá nebo ji v ceníku nechce. '
        .'Vyřadí se až po jeho souhlasu s kartou „Vyřadit z ceníku?“; do té doby položka platí. Položku z fotky faktury, kterou řemeslník ještě nepotvrdil, vyřadí hned. '.CardAnswerHints::IN_PHONE_SIGNED.' '
        .'Vyřazená položka zůstane v historii a na vydaných dokladech, ale zákazník ji už neuslyší a nepočítá se z ní; vrátit ji jde jen tak, že ji přidáš znovu (add_price_list_item). '
        .'Položku najdi přes search_records (druh price_list) a pošli její ID; když sedí víc položek, zeptej se, kterou myslí.';

    public function __construct(private CommandCards $cards, private RetirePriceListItemCommand $retire, private PhotoItemsCard $photoItems, private Actions $actions) {}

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
            ],
            'required' => ['price_list_item_id'],
        ], StrictSchema::JSON_FLAGS));
    }

    public function riskType(): string
    {
        // Přísnější ze dvou zápisů: vyřazení nepotvrzené položky z fotky (`FreeForUser`) a karta (`RaiseProposal`, `Free`).
        return DiscardPriceListItem::class;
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
        return [AssistantMode::Tradesman];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $given = is_string($call->input['price_list_item_id'] ?? null) ? $call->input['price_list_item_id'] : '';
        $id = RecordAddress::idOf($given, PriceListRecordKind::NAME);
        // Potvrzenou položku vyřadí jen karta s podpisem, i když je ještě na čekající kartě fotky.
        $confirmed = $id !== null && CompanyContext::run($run->turn->companyId, fn (): bool => PriceListItem::query()->whereKey($id)->where('state', PriceListItemState::Confirmed)->exists());
        $photoCard = $id === null || $confirmed ? null : $this->photoItems->holding($run, $id);
        if ($id !== null && $photoCard !== null) {
            $discarded = $this->actions->run($run->actor(), new DiscardPriceListItem($id), "{$run->idempotencyKey}:discard");

            return $discarded->ok() ? $this->photoItems->revise($call, $run, $photoCard) : ToolOutcome::error(self::NOT_RETIRED.$discarded->reason);
        }

        return $this->cards->raise($call, $run, fn (): Deferral|ToolOutcome => $this->proposal($id, $run), self::FAILED, self::REPLACING, cardInResult: true);
    }

    /** Karta „Vyřadit z ceníku?“ k položce firmy, nebo proč nevznikla. Volá se ve firmě tahu. */
    private function proposal(?string $id, ToolRun $run): Deferral|ToolOutcome
    {
        $item = $id === null ? null : PriceListItem::query()->find($id);
        if ($item === null) {
            return ToolOutcome::error(self::NOT_RETIRED.ChangePriceListItemPriceTool::NOT_FOUND);
        }
        $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
        $input = ['item_id' => $item->id, 'expected_version' => $item->version];
        try {
            $this->retire->validate($input, $subject);
        } catch (Rejection $rejection) {
            return ToolOutcome::error(self::NOT_RETIRED.$rejection->getMessage());
        }

        return new Deferral($subject, (string) $this->retire->text($input), new CommandCall(RetirePriceListItemCommand::NAME, $input));
    }
}
