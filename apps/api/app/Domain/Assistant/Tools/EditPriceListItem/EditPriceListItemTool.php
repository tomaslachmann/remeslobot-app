<?php

namespace App\Domain\Assistant\Tools\EditPriceListItem;

use App\Domain\Actions\Actions;
use App\Domain\Actions\InvocationKeys;
use App\Domain\Actions\Rejection;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CardAnswerHints\CardAnswerHints;
use App\Domain\Assistant\Tools\ChangePriceListItemPrice\ChangePriceListItemPriceTool;
use App\Domain\Assistant\Tools\ChangePriceListItemPrice\PriceChangeProposal;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ReadPriceList\PhotoItemsCard;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Documents\PriceBases\PriceBases;
use App\Domain\Drawer\Records\PriceList\PriceListRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\PriceList\Actions\CorrectPriceListItem;
use App\Domain\PriceList\Actions\EditConfirmedPriceListItem;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemOrigin;
use App\Domain\PriceList\PriceListItemState;
use App\Domain\Proposals\Commands\ChangePriceListItemPrice\ChangePriceListItemPriceCommand;
use App\Domain\Proposals\Commands\ConfirmPriceListItem\ConfirmPriceListItemCommand;
use App\Domain\Proposals\Commands\EditConfirmedPriceListItem\EditConfirmedPriceListItemCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Units\Money\MoneyInput;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;

/**
 * Úprava položky ceníku z věty řemeslníka `edit_price_list_item(price_list_item_id, name, unit, unit_price, vat_code, price_basis)`
 * (#525, story #524 UC-5), nástroj na entitu (zakladatel 9. 12. 2026): Bára pošle položku a jen to, co se mění. Nepotvrzenou
 * položku kód opraví hned ({@see CorrectPriceListItem}, zakladatel 25. 11. 2026: „nepotvrzenou položku Bára opraví sama
 * a dá novou kartu „Uložit do ceníku?““) a založí novou kartu „Uložit do ceníku?“, která čekající kartu téže položky
 * nahradí. Potvrzenou jen navrhne kartou „Změnit v ceníku?“ s Face ID ({@see EditConfirmedPriceListItemCommand},
 * zakladatel 8. 12. 2026); samotnou novou cenu potvrzené položky kartou změny ceny ({@see PriceChangeProposal}, tentýž
 * příkaz jako `change_price_list_item_price` Hlídače, review #2108 S2: řemeslník má na položku jeden nástroj).
 *
 * Novou podobu položky skládá {@see ItemShape}. Jen v režimu řemeslník. Týž nástroj mění i základ cen v ceníku
 * (`price_basis`, #526): kartou s Face ID ({@see PriceBasisCard}), bez položky.
 *
 * TODO(#746): případ v eval sadě (oprava jednotky nepotvrzené, sazba potvrzené, změna plátcovství).
 */
final readonly class EditPriceListItemTool implements TurnTool
{
    public const string NAME = 'edit_price_list_item';

    public const string NOT_EDITED = 'Položka ceníku se nezměnila: ';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string PRICE_WITH_MORE = 'novou cenu a k tomu název nebo sazbu potvrzené položky jednou kartou nezměníš. Pošli napřed jen cenu; název nebo sazbu pošli, až řemeslník kartu s cenou schválí.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string UNCHANGED = 'položka „%s“ už takhle v ceníku je (%s). Řekni řemeslníkovi, že to tak už je.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string CHANGED_MEANWHILE = 'položka se mezitím změnila. Najdi ji znovu a zavolej nástroj ještě jednou.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string WITHDRAWN = 'Položka ceníku se v tom nemění: položka „%s“ už takhle v ceníku je (%s). Čekající kartu s touhle změnou jsem stáhla, ať ji řemeslník omylem neschválí; řekni mu, že to zůstává, jak je, a nic dalšího k tomu nenavrhuj. Jiné čekající karty téže položky platí dál.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string VAT_CHANGES = 'Mění se i sazba DPH položky; řekni řemeslníkovi, jakou teď bude mít.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string VAT_AFTER_PRICE = 'Sazba DPH téhle položky k plátcovství firmy nesedí a změna ceny ji neopraví; až řemeslník cenu schválí, nabídni mu, že sazbu opravíš (úprava bez ceny).';

    private const string FAILED = 'Návrh nešel založit';

    /** Nová karta nahradí čekající kartu téže položky. */
    private const array REPLACING = ['item_id'];

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Opraví položku ceníku firmy, když ti řemeslník výslovně řekl jiný název, jednotku, cenu nebo sazbu DPH. '
        .'Pošli jen to, co se mění, ostatní null. Položku najdi přes search_records (druh price_list) a pošli její ID; když sedí víc položek, zeptej se, kterou myslí. '
        .'Položku, která čeká na potvrzení, opravíš hned a řemeslník dostane novou kartu „Uložit do ceníku?“. '
        .'U potvrzené položky začne změna platit až po jeho souhlasu s kartou „Změnit v ceníku?“. '.CardAnswerHints::IN_PHONE_SIGNED.' '
        .'Novou cenu potvrzené položky ve stejné jednotce pošli samotnou; název nebo sazbu k ní pošli, až řemeslník schválí cenu. Se změnou jednotky pošli i cenu v nové jednotce. '
        .'Ceny patří do ceníku, ne do paměti: cenu si přes remember nezapisuj. '
        .'Když known_so_far.price_list_vat_mismatch není nula, některým potvrzeným položkám nesedí sazba DPH k plátcovství firmy a zákazník jejich cenu neuslyší: nabídni řemeslníkovi, že sazbu opravíš. Když se firma stala plátcem, zeptej se ho i na to, jestli ceny v ceníku myslí s DPH, nebo bez DPH. '
        .'Když ti plátce DPH řekne, že ceny v ceníku myslí s DPH (nebo bez DPH), pošli jen price_basis a všechno ostatní null: platí pro celý ceník a začne platit až po jeho souhlasu s kartou.';

    public function __construct(
        private Actions $actions,
        private CommandCards $cards,
        private ConfirmPriceListItemCommand $confirm,
        private EditConfirmedPriceListItemCommand $edit,
        private PriceChangeProposal $price,
        private PriceBasisCard $basis,
        private PhotoItemsCard $photoItems,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'price_list_item_id' => ['type' => ['string', 'null'], 'description' => 'ID nebo adresa položky ceníku (price_list/…) z výsledku hledání; null, když měníš jen základ cen.'],
                'name' => ['type' => ['string', 'null'], 'maxLength' => 200, 'description' => 'Nový název v základním tvaru (1. pád); jinak null.'],
                'unit' => ['type' => ['string', 'null'], 'enum' => [...Unit::values(), null], 'description' => 'Nová jednotka; jinak null.'],
                'unit_price' => MoneyInput::schema('Nová cena za jednotku, jak ji řemeslník řekl; jinak null.', nullable: true),
                'vat_code' => ['type' => ['string', 'null'], 'enum' => ['standard', 'reduced', null], 'description' => 'Nová sazba DPH, jen když ji řemeslník řekl (standard = základní, reduced = snížená); jinak null.'],
                'price_basis' => ['type' => ['string', 'null'], 'enum' => [...PriceBases::registered()->names(), null], 'description' => 'Jak platí ceny v celém ceníku, jen když to řemeslník řekl (net = bez DPH, gross = s DPH); jinak null.'],
            ],
            'required' => ['price_list_item_id', 'name', 'unit', 'unit_price', 'vat_code', 'price_basis'],
        ], StrictSchema::JSON_FLAGS));
    }

    public function riskType(): string
    {
        // Přísnější ze dvou zápisů: oprava nepotvrzené položky (`FreeForUser`) a karta (`RaiseProposal`, `Free`).
        return CorrectPriceListItem::class;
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
        $basis = $call->input['price_basis'] ?? null;
        if (is_string($basis)) {
            $alone = array_filter(array_intersect_key($call->input, array_flip(['price_list_item_id', 'name', 'unit', 'unit_price', 'vat_code'])), fn (mixed $value): bool => $value !== null) === [];

            return $alone ? $this->basis->raise($call, $run, $basis) : ToolOutcome::error(PriceBasisCard::NOT_CHANGED.PriceBasisCard::ALONE);
        }
        $given = is_string($call->input['price_list_item_id'] ?? null) ? $call->input['price_list_item_id'] : '';
        $id = RecordAddress::idOf($given, PriceListRecordKind::NAME);
        $saidPrice = $call->input['unit_price'] ?? null;
        $price = $saidPrice === null ? null : MoneyInput::minorUnits($saidPrice);
        if ($saidPrice !== null && $price === null) {
            return ToolOutcome::error(self::NOT_EDITED.MoneyInput::INVALID);
        }
        $item = $id === null ? null : CompanyContext::run($run->turn->companyId, fn (): ?PriceListItem => PriceListItem::query()->find($id));
        if ($item === null) {
            return ToolOutcome::error(self::NOT_EDITED.ChangePriceListItemPriceTool::NOT_FOUND);
        }
        $shape = CompanyContext::run($run->turn->companyId, fn (): ItemShape => ItemShape::of($item, $call->input, $price));

        return $item->state === PriceListItemState::Unconfirmed ? $this->corrected($call, $run, $item, $shape) : $this->proposed($call, $run, $item, $shape);
    }

    /** Nepotvrzená položka: oprava hned a nová karta „Uložit do ceníku?“, která čekající kartu téže položky (nebo fotky) nahradí. */
    private function corrected(ToolCall $call, ToolRun $run, PriceListItem $item, ItemShape $shape): ToolOutcome
    {
        // Celý vstup opravy je v klíči: totéž volání z téže zprávy se přehraje, jiné z téže zprávy nezkončí konfliktem.
        $key = InvocationKeys::fromMessage('price_list_correction', $run->turn->lastInput(), $item->id, hash('sha256', $shape->name), $shape->unit, (string) $shape->unitPrice, $shape->vatCode ?? 'none');
        $corrected = $this->actions->run($run->actor(), new CorrectPriceListItem($item->id, $item->version, $shape->name, $shape->unit, $shape->unitPrice, $shape->vatCode, PriceListItemOrigin::Conversation), $key);
        if (! $corrected->ok() && ($corrected->data['code'] ?? null) !== 'correction_unchanged') {
            return ToolOutcome::error(self::NOT_EDITED.($corrected->reason ?? self::CHANGED_MEANWHILE));
        }
        $vatNote = $shape->vatCode !== $item->vat_code ? self::VAT_CHANGES : '';
        // Položka z fotky čeká na společné kartě (#63): oprava ji nahradí novou verzí, vlastní kartu položka nedostane.
        $photoCard = $this->photoItems->holding($run, $item->id);
        if ($photoCard !== null) {
            return self::noted($this->photoItems->revise($call, $run, $photoCard), $vatNote);
        }
        $version = is_int($corrected->data['version'] ?? null) ? $corrected->data['version'] : $item->version;
        $input = ['item_id' => $item->id, 'expected_version' => $version, 'vat_code' => $shape->vatCode];
        $outcome = $this->cards->raise($call, $run, function () use ($input, $run): Deferral|ToolOutcome {
            $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
            try {
                $this->confirm->validate($input, $subject);
            } catch (Rejection $rejection) {
                return ToolOutcome::error(self::NOT_EDITED.$rejection->getMessage());
            }

            return new Deferral($subject, (string) $this->confirm->text($input), new CommandCall(ConfirmPriceListItemCommand::NAME, $input));
        }, self::FAILED, self::REPLACING, cardInResult: true);

        return self::noted($outcome, $vatNote);
    }

    /**
     * Potvrzená položka: karta „Změnit v ceníku…?“ s podpisem. Když se úprava vrátí na podobu, kterou položka už má,
     * čekající karty téže položky s tím, co se vrací, se stáhnou, ať nejdou omylem podepsat (review #2108 S1 a S5,
     * stejně jako změna ceny v review #1835 S1).
     */
    private function proposed(ToolCall $call, ToolRun $run, PriceListItem $item, ItemShape $shape): ToolOutcome
    {
        $withdraw = [];
        $note = '';
        $outcome = $this->cards->raise($call, $run, function () use ($item, $shape, $run, &$withdraw, &$note): Deferral|ToolOutcome {
            return $this->editCard($item, $shape, $run, $withdraw, $note);
        }, self::FAILED, self::REPLACING, cardInResult: true);
        $said = sprintf(self::WITHDRAWN, $item->name, $item->spokenUnitPrice());
        $withdrawn = null;
        foreach ($withdraw as $cardId) {
            $withdrawn = $this->cards->withdrawn($run, $cardId, $said);
            if ($withdrawn?->isError === true) {
                return $withdrawn;
            }
        }

        return $withdrawn ?? self::noted($outcome, $note);
    }

    /**
     * Karta úpravy potvrzené položky. Samotná nová cena ve stejné jednotce jde kartou změny ceny ({@see PriceChangeProposal},
     * jediná cesta změny ceny, review #2108 S2) a sazbu nechá, jakou položka má, i když nesedí: změna ceny sazbu nehlídá,
     * kdežto úprava nesedící sazbu odmítne, proto napřed cena a oprava sazby po ní (S4). Nová cena spolu s názvem nebo sazbou jednou kartou nejde, doménové operace jsou dvě.
     * Bez změny zapíše do `$withdraw` čekající karty toho, co Bára poslala (nic = všechny). Do `$note` větu pro model
     * navíc. Volá se ve firmě tahu.
     *
     * @param  list<string>  $withdraw
     */
    private function editCard(PriceListItem $item, ItemShape $shape, ToolRun $run, array &$withdraw, string &$note): Deferral|ToolOutcome
    {
        $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
        $sameUnit = $shape->unit === $item->unit->value;
        $newPrice = $sameUnit && $shape->unitPrice !== $item->unit_price;
        if ($newPrice && ! $shape->saidVat && $shape->name === $item->name) {
            return $this->priceCard($item, $shape, $subject, $note);
        }
        $input = [
            'item_id' => $item->id,
            'expected_version' => $item->version,
            'name' => $shape->name,
            'unit' => $shape->unit,
            'vat_code' => $shape->vatCode,
            'unit_price' => $sameUnit || ! $shape->saidPrice ? null : $shape->unitPrice,
        ];
        try {
            $this->edit->validate($input, $subject);
        } catch (Rejection $rejection) {
            if ($rejection->reasonCode !== EditConfirmedPriceListItem::UNCHANGED) {
                return ToolOutcome::error(self::NOT_EDITED.$rejection->getMessage());
            }
            if ($newPrice) {
                return $this->priceCard($item, $shape, $subject, $note);
            }
            $returning = array_keys(array_filter([ChangePriceListItemPriceCommand::NAME => $shape->saidPrice, EditConfirmedPriceListItemCommand::NAME => $shape->saidOther]));
            foreach ($returning === [] ? [EditConfirmedPriceListItemCommand::NAME, ChangePriceListItemPriceCommand::NAME] : $returning as $command) {
                array_push($withdraw, ...CommandCards::pending($subject, $command, ['item_id' => [$item->id]])->map(fn (Proposal $card): string => $card->id)->all());
            }

            return ToolOutcome::error(self::NOT_EDITED.sprintf(self::UNCHANGED, $item->name, $item->spokenUnitPrice()));
        }
        if ($newPrice) {
            return ToolOutcome::error(self::NOT_EDITED.self::PRICE_WITH_MORE);
        }
        $note = $shape->vatCode !== $item->vat_code ? self::VAT_CHANGES : '';

        return new Deferral($subject, (string) $this->edit->text($input), new CommandCall(EditConfirmedPriceListItemCommand::NAME, $input));
    }

    /**
     * Karta změny ceny potvrzené položky, nebo proč nevznikla; sazbu nechá, jakou položka má. Když k plátcovství nesedí,
     * do `$note` dá, ať ji Bára nabídne opravit po schválení ceny (review #2108 S4). Volá se ve firmě tahu.
     */
    private function priceCard(PriceListItem $item, ItemShape $shape, SubjectRef $subject, string &$note): Deferral|ToolOutcome
    {
        $note = $shape->vatFits ? '' : self::VAT_AFTER_PRICE;
        try {
            return $this->price->of($item, $shape->unitPrice, $subject);
        } catch (Rejection $rejection) {
            return ToolOutcome::error(self::NOT_EDITED.$rejection->getMessage());
        }
    }

    /** Výsledek s větou `$note` navíc (sazba, review #2108 L4 a S4); chyba a prázdná věta beze změny. */
    private static function noted(ToolOutcome $outcome, string $note): ToolOutcome
    {
        return $outcome->isError || $note === '' ? $outcome : $outcome->saying($outcome->text.' '.$note);
    }
}
