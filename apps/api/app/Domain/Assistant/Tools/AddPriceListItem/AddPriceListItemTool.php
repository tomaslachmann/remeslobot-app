<?php

namespace App\Domain\Assistant\Tools\AddPriceListItem;

use App\Domain\Actions\Actions;
use App\Domain\Actions\InvocationKeys;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CardAnswerHints\CardAnswerHints;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ReadPriceList\PhotoItemsCard;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Company\Company;
use App\Domain\Company\Vat\DefaultVatCode;
use App\Domain\Crystallization\Sentences\Item\FreeItemCard;
use App\Domain\Documents\PriceBases\PriceBases;
use App\Domain\PriceList\Actions\AddPriceListItem;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemOrigin;
use App\Domain\PriceList\PriceListItemState;
use App\Domain\Proposals\Commands\ConfirmPriceListItem\ConfirmPriceListItemCommand;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Units\Money\MoneyInput;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;

/**
 * Položka ceníku z věty řemeslníka `add_price_list_item(name, unit, unit_price, vat_code)` (#1481, story #524): Bára pošle
 * název, jednotku a cenu za jednotku, jak je řekl, kód zapíše nepotvrzenou položku s původem `conversation`
 * ({@see AddPriceListItem}, zakladatel 5. 11. 2026: „Zapsat a nechat potvrdit (Recommended)“) a založí kartu „Uložit do
 * ceníku?“ ({@see ConfirmPriceListItemCommand}, vždy s podpisem). Sazba je výchozí sazba firmy (zakladatel 17. 11. 2026:
 * „Výchozí sazba firmy (Recommended)“); jinou pošle model jen tehdy, když ji řemeslník řekl, a nová karta pak nahradí
 * čekající kartu téže položky (`$replacing = ['item_id']`, rozhodnutí orchestrátora v #1481).
 *
 * Položka se stejným názvem a jednotkou, která čeká se stejnou cenou, dostane kartu na sebe; s jinou cenou nebo
 * potvrzená kartu nemá a Bára dostane proč (stejné pravidlo jako volná položka diktátu, {@see FreeItemCard}). Totéž volání
 * z téže zprávy nic nového nezaloží (klíč {@see InvocationKeys::fromMessage()}, stejná čekající karta). Jen v režimu
 * řemeslník; nepotvrzená položka zákazníkovi cenu nedá (tvrzení `price` bere jen potvrzené).
 *
 * TODO(#746): případ v eval sadě (položka z věty, jednotka mimo seznam, řečená sazba).
 */
final readonly class AddPriceListItemTool implements TurnTool
{
    public const string NAME = 'add_price_list_item';

    public const string NOT_ADDED = 'Do ceníku se nic nezapsalo: ';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string CONFIRMED = 'Tuhle položku se stejnou jednotkou už má řemeslník v ceníku potvrzenou za %s. Řekni mu, že v ceníku už je.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string WAITING_OTHER_PRICE = 'Tahle položka se stejnou jednotkou už čeká na potvrzení s cenou %s, nic jsem neměnila. Řekni to řemeslníkovi.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string WAITING_WITH_PHOTO = 'Položka už za tuhle cenu čeká na potvrzení spolu s ostatními z fotky. Jinou sazbu jí nastav přes edit_price_list_item.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string FIRST_ITEM = 'Je to první položka ceníku a firma je plátce DPH; ceny v ceníku teď znamenají ceny %s. Zeptej se řemeslníka, jestli své ceny uvádí s DPH, nebo bez DPH. Když je myslí jinak, změň základ cen přes edit_price_list_item (price_basis).';

    private const string FAILED = 'Návrh nešel založit';

    /** Nová karta nahradí čekající kartu téže položky. */
    private const array REPLACING = ['item_id'];

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Zapíše do ceníku firmy položku, kterou ti řemeslník výslovně řekl: název, jednotku a cenu za jednotku. '
        .'Platit začne až po jeho souhlasu s kartou „Uložit do ceníku?“. '.CardAnswerHints::IN_PHONE_SIGNED.' '
        .'Ceny patří do ceníku, ne do paměti: cenu si přes remember nezapisuj. '
        .'Název pošli v základním tvaru (1. pád). Když řekl jednotku, která v seznamu není, nezapisuj a zeptej se, kterou ze seznamu myslí. '
        .'Sazbu DPH pošli jen tehdy, když ji řemeslník výslovně řekl, jinak null a platí výchozí sazba firmy. '
        .'Když chce u položky, která čeká na potvrzení, jinou sazbu, zavolej nástroj znovu se stejnou položkou a řečenou sazbou: nová karta nahradí čekající.';

    public function __construct(private Actions $actions, private CommandCards $cards, private ConfirmPriceListItemCommand $confirm, private PhotoItemsCard $photoItems) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'maxLength' => 200, 'description' => 'Název položky v základním tvaru, třeba „Kotvení lišt“.'],
                'unit' => ['type' => 'string', 'enum' => Unit::values(), 'description' => 'Jednotka, za kterou cena platí.'],
                'unit_price' => MoneyInput::schema('Cena za jednotku, jak ji řemeslník řekl.'),
                'vat_code' => ['type' => ['string', 'null'], 'enum' => ['standard', 'reduced', null], 'description' => 'Sazba DPH, jen když ji řemeslník řekl (standard = základní, reduced = snížená); jinak null.'],
            ],
            'required' => ['name', 'unit', 'unit_price', 'vat_code'],
        ], StrictSchema::JSON_FLAGS));
    }

    public function riskType(): string
    {
        // Přísnější ze dvou zápisů: položka ceníku (`FreeForUser`) a karta (`RaiseProposal`, `Free`).
        return AddPriceListItem::class;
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
        $name = is_string($call->input['name'] ?? null) ? $call->input['name'] : '';
        $unit = is_string($call->input['unit'] ?? null) ? $call->input['unit'] : '';
        $price = MoneyInput::minorUnits($call->input['unit_price'] ?? null);
        if ($price === null) {
            return ToolOutcome::error(self::NOT_ADDED.MoneyInput::INVALID);
        }
        $saidVat = is_string($call->input['vat_code'] ?? null) ? $call->input['vat_code'] : null;
        $vat = $saidVat ?? CompanyContext::run($run->turn->companyId, fn (): ?string => DefaultVatCode::for(Company::current()->vat_payer));
        // Celý vstup zápisu je v klíči: totéž volání z téže zprávy se přehraje, jiné z téže zprávy nezkončí konfliktem.
        $key = InvocationKeys::fromMessage('price_list_item', $run->turn->lastInput(), hash('sha256', $name), $unit, (string) $price, $vat ?? 'none');
        $written = $this->actions->run($run->actor(), new AddPriceListItem($name, $unit, $price, $vat, PriceListItemOrigin::Conversation), $key);
        // Nepotvrzená položka z fotky čeká na společné kartě (#63), vlastní kartu vedle ní nedostane.
        $itemId = $written->data['item_id'] ?? null;
        $waits = ! $written->ok() && is_string($itemId) && CompanyContext::run($run->turn->companyId, fn (): bool => (new FreeItemCard('', $price, $vat))($written) !== null);
        $photoCard = $waits ? $this->photoItems->holding($run, $itemId) : null;
        if ($photoCard !== null) {
            $revised = $this->photoItems->revise($call, $run, $photoCard);

            return $revised->isError ? $revised : $revised->saying($revised->text.' '.self::WAITING_WITH_PHOTO);
        }

        $outcome = $this->cards->raise($call, $run, fn (): Deferral|ToolOutcome => $this->proposal($written, $price, $vat, $saidVat, $run), self::FAILED, self::REPLACING, cardInResult: true);
        $first = $outcome->isError || ! $written->ok() ? null : CompanyContext::run($run->turn->companyId, fn (): ?string => self::firstItemOfPayer());

        return $first === null ? $outcome : $outcome->saying($outcome->text.' '.$first);
    }

    /**
     * Věta pro model u první položky ceníku plátce DPH (#526, zakladatel 25. 11. 2026: „U první položky (Doporučeno)“):
     * ať se zeptá, jestli řemeslník ceny uvádí s DPH, nebo bez. Volá se jen po zápisu nové položky; když v ceníku je
     * i jiná položka (v jakémkoli stavu), nebo u neplátce `null`. Volá se ve firmě tahu.
     */
    private static function firstItemOfPayer(): ?string
    {
        $company = Company::current();
        if (! $company->vat_payer || PriceListItem::query()->count() !== 1) {
            return null;
        }

        return sprintf(self::FIRST_ITEM, PriceBases::registered()->get($company->price_basis)->spoken());
    }

    /** Karta „Uložit do ceníku?“ k zapsané nebo čekající položce, nebo proč nevznikla. Volá se ve firmě tahu. */
    private function proposal(Result $written, int $price, ?string $vat, ?string $saidVat, ToolRun $run): Deferral|ToolOutcome
    {
        $card = (new FreeItemCard('', $price, $vat))($written);
        if ($card === null) {
            return ToolOutcome::error(self::NOT_ADDED.self::notAdded($written));
        }
        // Řečená sazba platí i pro položku, která už čeká. Bez ní platí sazba čekající karty téže položky (řečená
        // dřív, review #1830 S1), jinak sazba, se kterou se položka zapsala.
        $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
        $input = ['vat_code' => $saidVat ?? self::pendingVat($subject, data_get($card->input, 'item_id')) ?? $card->input['vat_code']] + $card->input;
        try {
            $this->confirm->validate($input, $subject);
        } catch (Rejection $rejection) {
            return ToolOutcome::error(self::NOT_ADDED.$rejection->getMessage());
        }

        return new Deferral($subject, (string) $this->confirm->text($input), new CommandCall(ConfirmPriceListItemCommand::NAME, $input));
    }

    /** Sazba poslední čekající karty „Uložit do ceníku?“ položky `$itemId` na subjektu tahu, nebo `null`. */
    private static function pendingVat(SubjectRef $subject, mixed $itemId): ?string
    {
        $pending = is_string($itemId) ? CommandCards::pending($subject, ConfirmPriceListItemCommand::NAME, ['item_id' => [$itemId]])->last() : null;
        $vat = data_get($pending?->payload, 'command.input.vat_code');

        return is_string($vat) ? $vat : null;
    }

    /**
     * Proč karta nevznikla: položka už v ceníku je (potvrzená, nebo čeká s jinou cenou), nebo zápis odmítnutý
     * (název, cena, sazba). Jednotku mimo výčet odmítne už schéma volání.
     */
    private static function notAdded(Result $written): string
    {
        $itemId = $written->data['item_id'] ?? null;
        $existing = $written->ok() || ! is_string($itemId) ? null : PriceListItem::query()->find($itemId);
        if ($existing !== null) {
            return sprintf($existing->state === PriceListItemState::Unconfirmed ? self::WAITING_OTHER_PRICE : self::CONFIRMED, $existing->spokenUnitPrice());
        }

        return (string) $written->reason;
    }
}
