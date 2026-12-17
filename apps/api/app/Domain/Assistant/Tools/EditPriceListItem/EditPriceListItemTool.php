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
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Company\Company;
use App\Domain\Company\Vat\DefaultVatCode;
use App\Domain\Drawer\Records\PriceList\PriceListRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\PriceList\Actions\CorrectPriceListItem;
use App\Domain\PriceList\Actions\EditConfirmedPriceListItem;
use App\Domain\PriceList\PriceListItem;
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
 * Úprava položky ceníku z věty řemeslníka `edit_price_list_item(price_list_item_id, name, unit, unit_price, vat_code)`
 * (#525, story #524 UC-5), nástroj na entitu (zakladatel 9. 12. 2026): Bára pošle položku a jen to, co se mění. Nepotvrzenou
 * položku kód opraví hned ({@see CorrectPriceListItem}, zakladatel 25. 11. 2026: „nepotvrzenou položku Bára opraví sama
 * a dá novou kartu „Uložit do ceníku?““) a založí novou kartu „Uložit do ceníku?“, která čekající kartu téže položky
 * nahradí. Potvrzenou jen navrhne kartou „Změnit v ceníku?“ s Face ID ({@see EditConfirmedPriceListItemCommand},
 * zakladatel 8. 12. 2026); samotnou novou cenu potvrzené položky kartou změny ceny ({@see PriceChangeProposal}, tentýž
 * příkaz jako `change_price_list_item_price` Hlídače, review #2108 S2: řemeslník má na položku jeden nástroj).
 *
 * Sazba: řečená, jinak ta, co položka má, když sedí k plátcovství firmy; plátce bez sazby dostane výchozí sazbu firmy,
 * neplátce žádnou (rozhodnutí implementace #525: položka po změně plátcovství se opraví i bez řečené sazby a karta
 * novou sazbu ukáže). Jen v režimu řemeslník.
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
    public const string WITHDRAWN = 'Položka ceníku se nemění: položka „%s“ už takhle v ceníku je (%s). Čekající kartu se změnou téže položky jsem stáhla, ať ji řemeslník omylem neschválí; řekni mu, že položka zůstává, jak je, a nic dalšího nenavrhuj.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string VAT_CHANGES = 'Mění se i sazba DPH položky; řekni řemeslníkovi, jakou teď bude mít.';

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
        .'Když known_so_far.price_list_vat_mismatch není nula, některým potvrzeným položkám nesedí sazba DPH k plátcovství firmy a zákazník jejich cenu neuslyší: nabídni řemeslníkovi, že sazbu opravíš.';

    public function __construct(
        private Actions $actions,
        private CommandCards $cards,
        private ConfirmPriceListItemCommand $confirm,
        private EditConfirmedPriceListItemCommand $edit,
        private PriceChangeProposal $price,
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
                'price_list_item_id' => ['type' => 'string', 'description' => 'ID nebo adresa položky ceníku (price_list/…) z výsledku hledání.'],
                'name' => ['type' => ['string', 'null'], 'maxLength' => 200, 'description' => 'Nový název v základním tvaru (1. pád); jinak null.'],
                'unit' => ['type' => ['string', 'null'], 'enum' => [...Unit::values(), null], 'description' => 'Nová jednotka; jinak null.'],
                'unit_price' => MoneyInput::schema('Nová cena za jednotku, jak ji řemeslník řekl; jinak null.', nullable: true),
                'vat_code' => ['type' => ['string', 'null'], 'enum' => ['standard', 'reduced', null], 'description' => 'Nová sazba DPH, jen když ji řemeslník řekl (standard = základní, reduced = snížená); jinak null.'],
            ],
            'required' => ['price_list_item_id', 'name', 'unit', 'unit_price', 'vat_code'],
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
        $shape = CompanyContext::run($run->turn->companyId, fn (): array => self::shape($item, $call->input, $price));
        $outcome = $item->state === PriceListItemState::Unconfirmed ? $this->corrected($call, $run, $item, $shape) : $this->proposed($call, $run, $item, $shape);

        // Sazbu může změnit i kód (nesedí k plátcovství): Bára ji má řemeslníkovi říct sama (review #2108 L4).
        return ! $outcome->isError && $shape['vat_code'] !== $item->vat_code ? $outcome->saying($outcome->text.' '.self::VAT_CHANGES) : $outcome;
    }

    /**
     * Nepotvrzená položka: oprava hned a nová karta „Uložit do ceníku?“, která čekající kartu téže položky nahradí.
     *
     * @param  array{name: string, unit: string, unit_price: int, vat_code: string|null, said_price: bool}  $shape
     */
    private function corrected(ToolCall $call, ToolRun $run, PriceListItem $item, array $shape): ToolOutcome
    {
        // Celý vstup opravy je v klíči: totéž volání z téže zprávy se přehraje, jiné z téže zprávy nezkončí konfliktem.
        $key = InvocationKeys::fromMessage('price_list_correction', $run->turn->lastInput(), $item->id, hash('sha256', $shape['name']), $shape['unit'], (string) $shape['unit_price'], $shape['vat_code'] ?? 'none');
        $corrected = $this->actions->run($run->actor(), new CorrectPriceListItem($item->id, $item->version, $shape['name'], $shape['unit'], $shape['unit_price'], $shape['vat_code']), $key);
        if (! $corrected->ok() && ($corrected->data['code'] ?? null) !== 'correction_unchanged') {
            return ToolOutcome::error(self::NOT_EDITED.($corrected->reason ?? self::CHANGED_MEANWHILE));
        }
        $version = is_int($corrected->data['version'] ?? null) ? $corrected->data['version'] : $item->version;
        $input = ['item_id' => $item->id, 'expected_version' => $version, 'vat_code' => $shape['vat_code']];

        return $this->cards->raise($call, $run, function () use ($input, $run): Deferral|ToolOutcome {
            $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
            try {
                $this->confirm->validate($input, $subject);
            } catch (Rejection $rejection) {
                return ToolOutcome::error(self::NOT_EDITED.$rejection->getMessage());
            }

            return new Deferral($subject, (string) $this->confirm->text($input), new CommandCall(ConfirmPriceListItemCommand::NAME, $input));
        }, self::FAILED, self::REPLACING, cardInResult: true);
    }

    /**
     * Potvrzená položka: karta „Změnit v ceníku…?“ s podpisem. Když se úprava vrátí na podobu, kterou položka už má,
     * čekající karty změny téže položky (úprava i cena) se stáhnou, ať nejdou omylem podepsat (review #2108 S1,
     * stejně jako změna ceny v review #1835 S1).
     *
     * @param  array{name: string, unit: string, unit_price: int, vat_code: string|null, said_price: bool}  $shape
     */
    private function proposed(ToolCall $call, ToolRun $run, PriceListItem $item, array $shape): ToolOutcome
    {
        $withdraw = [];
        $outcome = $this->cards->raise($call, $run, function () use ($item, $shape, $run, &$withdraw): Deferral|ToolOutcome {
            return $this->editCard($item, $shape, $run, $withdraw);
        }, self::FAILED, self::REPLACING, cardInResult: true);
        $said = sprintf(self::WITHDRAWN, $item->name, $item->spokenUnitPrice());
        $withdrawn = null;
        foreach ($withdraw as $cardId) {
            $withdrawn = $this->cards->withdrawn($run, $cardId, $said);
            if ($withdrawn?->isError === true) {
                return $withdrawn;
            }
        }

        return $withdrawn ?? $outcome;
    }

    /**
     * Karta úpravy potvrzené položky. Samotná nová cena ve stejné jednotce jde kartou změny ceny ({@see PriceChangeProposal},
     * jediná cesta změny ceny, review #2108 S2); nová cena spolu s názvem nebo sazbou jednou kartou nejde, doménové
     * operace jsou dvě. Bez změny zapíše do `$withdraw` čekající karty změny téže položky. Volá se ve firmě tahu.
     *
     * @param  array{name: string, unit: string, unit_price: int, vat_code: string|null, said_price: bool}  $shape
     * @param  list<string>  $withdraw
     */
    private function editCard(PriceListItem $item, array $shape, ToolRun $run, array &$withdraw): Deferral|ToolOutcome
    {
        $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
        $sameUnit = $shape['unit'] === $item->unit->value;
        $newPrice = $sameUnit && $shape['unit_price'] !== $item->unit_price;
        $input = [
            'item_id' => $item->id,
            'expected_version' => $item->version,
            'name' => $shape['name'],
            'unit' => $shape['unit'],
            'vat_code' => $shape['vat_code'],
            'unit_price' => $sameUnit || ! $shape['said_price'] ? null : $shape['unit_price'],
        ];
        try {
            $this->edit->validate($input, $subject);
        } catch (Rejection $rejection) {
            if ($rejection->reasonCode !== EditConfirmedPriceListItem::UNCHANGED) {
                return ToolOutcome::error(self::NOT_EDITED.$rejection->getMessage());
            }
            if ($newPrice) {
                return $this->priceCard($item, $shape['unit_price'], $subject);
            }
            $pending = fn (string $command): array => CommandCards::pending($subject, $command, ['item_id' => [$item->id]])->map(fn (Proposal $card): string => $card->id)->all();
            $withdraw = [...$pending(EditConfirmedPriceListItemCommand::NAME), ...$pending(ChangePriceListItemPriceCommand::NAME)];

            return ToolOutcome::error(self::NOT_EDITED.sprintf(self::UNCHANGED, $item->name, $item->spokenUnitPrice()));
        }
        if ($newPrice) {
            return ToolOutcome::error(self::NOT_EDITED.self::PRICE_WITH_MORE);
        }

        return new Deferral($subject, (string) $this->edit->text($input), new CommandCall(EditConfirmedPriceListItemCommand::NAME, $input));
    }

    /** Karta změny ceny potvrzené položky, nebo proč nevznikla. Volá se ve firmě tahu. */
    private function priceCard(PriceListItem $item, int $price, SubjectRef $subject): Deferral|ToolOutcome
    {
        try {
            return $this->price->of($item, $price, $subject);
        } catch (Rejection $rejection) {
            return ToolOutcome::error(self::NOT_EDITED.$rejection->getMessage());
        }
    }

    /**
     * Celá nová podoba položky: řečené hodnoty, jinak ty, co položka má. Sazba řečená, jinak sazba položky, když sedí
     * k plátcovství firmy, jinak výchozí sazba firmy. Volá se ve firmě tahu.
     *
     * @param  array<string, mixed>  $said
     * @return array{name: string, unit: string, unit_price: int, vat_code: string|null, said_price: bool}
     */
    private static function shape(PriceListItem $item, array $said, ?int $price): array
    {
        $payer = Company::current()->vat_payer;
        $saidVat = is_string($said['vat_code'] ?? null) ? $said['vat_code'] : null;

        return [
            'name' => is_string($said['name'] ?? null) ? trim($said['name']) : $item->name,
            'unit' => is_string($said['unit'] ?? null) ? $said['unit'] : $item->unit->value,
            'unit_price' => $price ?? $item->unit_price,
            'vat_code' => $saidVat ?? ($item->fitsVatPayer($payer) ? $item->vat_code : DefaultVatCode::for($payer)),
            'said_price' => $price !== null,
        ];
    }
}
