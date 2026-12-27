<?php

namespace App\Domain\Assistant\Tools\ReadPriceList;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Rejection;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\PriceList\Actions\CorrectPriceListItem;
use App\Domain\PriceList\Photos\PhotoPrices;
use App\Domain\PriceList\Photos\PricePhotoReader;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemOrigin;
use App\Domain\PriceList\PriceListItemState;
use App\Domain\Proposals\Actions\WithdrawProposal;
use App\Domain\Proposals\Commands\ConfirmPriceListItem\ConfirmPriceListItemCommand;
use App\Domain\Proposals\Commands\ConfirmPriceListItems\ConfirmPriceListItemsCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Withdrawals\PhotoPrices\UnclearPhotoPricesWithdrawal;
use App\Domain\Proposals\Withdrawals\PriceBasis\PriceBasisWithdrawal;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Jedna karta položek z jedné fotky (#63, {@see ConfirmPriceListItemsCommand}) pro nástroje Báry: přečtení fotky ji
 * založí, oprava a vyřazení jedné položky větou ji nahradí novou verzí ({@see CommandCards}, podle `photo_id`), nikdy
 * nezaloží vedle ní samostatnou kartu položky. Obsah je vždy aktuální stav položek, které jsou pořád nepotvrzené.
 *
 * @phpstan-import-type PhotoReading from PricePhotoReader
 * @phpstan-import-type PricedLine from PhotoPrices
 * @phpstan-import-type SaidPrices from PhotoPrices
 */
final readonly class PhotoItemsCard
{
    /** TODO(#746): text pro model bez evalu. */
    public const string EMPTY = 'Z fotky už na potvrzení nečeká žádná položka.';

    private const string FAILED = 'Návrh nešel založit';

    private const array REPLACING = ['photo_id'];

    /** Důvody stažení, po kterých se položky potvrdí zase společně: ceny na kartě přestaly platit, řemeslník o ní nerozhodl. */
    private const array REOPENED = [PriceBasisWithdrawal::NAME, UnclearPhotoPricesWithdrawal::NAME];

    public function __construct(private CommandCards $cards, private ConfirmPriceListItemsCommand $command, private Actions $actions) {}

    /**
     * Karta položek `$itemIds` z fotky `$photoId`, jejichž ceny jsou podle `$said`; čekající kartu téže fotky nahradí, stejná zůstane.
     *
     * @param  list<string>  $itemIds
     * @param  SaidPrices  $said
     */
    public function raise(ToolCall $call, ToolRun $run, string $photoId, array $itemIds, array $said): ToolOutcome
    {
        return $this->cards->raise($call, $run, function () use ($run, $photoId, $itemIds, $said): Deferral|ToolOutcome {
            $items = self::unconfirmed($itemIds)->keyBy('id');
            // Položka, která mezitím čeká na své vlastní kartě, by na dvou kartách zablokovala podpis té druhé.
            $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
            $single = CommandCards::pending($subject, ConfirmPriceListItemCommand::NAME, ['item_id' => $itemIds])->map(fn (Proposal $card): mixed => data_get($card->payload, 'command.input.item_id'));
            $entries = [];
            foreach (array_unique($itemIds) as $id) {
                $item = $items->get($id);
                if ($item !== null && ! $single->contains($id)) {
                    $entries[] = ['item_id' => $item->id, 'expected_version' => $item->version, 'vat_code' => $item->vat_code];
                }
            }
            if ($entries === []) {
                return new ToolOutcome(self::EMPTY);
            }
            $input = ['photo_id' => $photoId, 'items' => $entries, 'said' => $said];

            return new Deferral($subject, (string) $this->command->text($input), new CommandCall(ConfirmPriceListItemsCommand::NAME, $input));
        }, self::FAILED, self::REPLACING, cardInResult: true);
    }

    /**
     * Karta fotky, ke které patří věta řemeslníka o položce `$itemId`: poslední, na které položka je, pokud o ní ještě
     * nerozhodl ({@see self::undecided()}). Stažená jen tehdy, když ji stáhl důvod z {@see self::REOPENED} (položky se pak
     * potvrdí zase společně) nebo totéž volání, kterému přerušení nedalo založit novou. `null` = platí samostatná karta položky.
     */
    public function holding(ToolRun $run, string $itemId): ?Proposal
    {
        return CompanyContext::run($run->turn->companyId, function () use ($run, $itemId): ?Proposal {
            $card = self::withItem(app(TurnSubjects::class)->proposalSubjectOf($run->turn), $itemId)->orderByDesc('created_at')->orderByDesc('id')->first();
            if ($card === null || ! self::undecided($card)) {
                return null;
            }
            if ($card->status !== ProposalStatus::Withdrawn || in_array($card->withdrawal['reason'] ?? null, self::REOPENED, true)) {
                return $card;
            }
            $own = array_filter(['replaces', 'withdraws'], fn (string $step): bool => $this->actions->completed($run->actor(), WithdrawProposal::class, "{$run->idempotencyKey}:{$step}:{$card->id}") !== null);

            return $own === [] ? null : $card;
        });
    }

    /** Nerozhodl o kartě řemeslník? Čeká, je stažená, nebo ji schválil a neprovedla se (položka se mezitím změnila). */
    public static function undecided(Proposal $card): bool
    {
        return in_array($card->status, [ProposalStatus::Pending, ProposalStatus::Withdrawn], true) || $card->outcome === SettlementOutcome::Failed;
    }

    /**
     * Stáhne kartu `$card`, pokud čeká: ceny na ní řemeslník zpochybnil a `$missing` z dokladu nejde poznat. Důvod stažení
     * drží, podle čeho ceny položek teď jsou (`$said` z {@see self::repriced()}). Řekne `$text`.
     *
     * @param  list<string>  $missing
     * @param  SaidPrices  $said
     */
    public function withdraw(ToolRun $run, Proposal $card, array $missing, array $said, string $text): ToolOutcome
    {
        $withdrawn = $card->status !== ProposalStatus::Pending
            || $this->actions->run($run->actor(), new WithdrawProposal($card->id, withdrawal: UnclearPhotoPricesWithdrawal::of($missing, $said)), "{$run->idempotencyKey}:withdraws:{$card->id}")->ok();

        return $withdrawn ? new ToolOutcome($text) : ToolOutcome::error(CommandCards::DECIDED_MEANWHILE);
    }

    /**
     * Přepočítá nepotvrzené položky karty `$card` podle toho, co řemeslník o cenách na dokladu řekl až po přečtení (#63);
     * údaj, který v `$said` chybí, zůstává ten, podle kterého jsou ceny na kartě teď. Mění jen položku z fotky, jejíž cena
     * a sazba tomu pořád odpovídá; jinou, třeba mezitím opravenou větou, nechá a vrátí v `kept`. S `missing` podle nejasného
     * údaje nezmění nic; základ, který je jasný, přepočte i tehdy, když nejde poznat jen to, kterých položek se týká sazba.
     *
     * @param  PhotoReading  $reading
     * @param  SaidPrices  $said
     * @return array{missing: list<string>, kept: list<array<string, string>>, said: SaidPrices} `said` = podle čeho jsou ceny teď
     *
     * @throws Rejection přepočtená částka mimo rozsah
     */
    public function repriced(ToolRun $run, Proposal $card, array $reading, array $said): array
    {
        $company = $run->turn->companyId;
        $applied = self::saidOf($card);
        $said = ['price_basis' => $said['price_basis'] ?? $applied['price_basis'], 'vat_code' => $said['vat_code'] ?? $applied['vat_code']];
        ['items' => $items, 'missing' => $missing] = self::prices($company, $reading, $said);
        if ($missing === [PhotoPrices::RATE_SCOPE]) {
            $said = ['price_basis' => $said['price_basis'], 'vat_code' => $applied['vat_code']];
            $items = self::prices($company, $reading, $said)['items'];
        } elseif ($missing !== []) {
            return ['missing' => $missing, 'kept' => [], 'said' => $applied];
        }
        if ($said === $applied) {
            return ['missing' => $missing, 'kept' => [], 'said' => $applied];
        }
        $before = self::prices($company, $reading, $applied)['items'];
        $kept = [];
        foreach (CompanyContext::run($company, fn (): array => self::unconfirmed(self::itemsOf($card))->all()) as $item) {
            $now = ['name' => $item->name, 'unit' => $item->unit->value, 'unit_price' => $item->unit_price, 'vat_code' => $item->vat_code];
            if (in_array($now, $items, true)) {
                continue;
            }
            $index = $item->origin === PriceListItemOrigin::Photo ? array_search($now, $before, true) : false;
            $new = $index === false ? null : $items[$index] ?? null;
            if ($new === null || ! $this->actions->run($run->actor(), new CorrectPriceListItem($item->id, $item->version, $new['name'], $new['unit'], $new['unit_price'], $new['vat_code'], PriceListItemOrigin::Photo), "{$run->idempotencyKey}:reprice:{$item->id}")->ok()) {
                $kept[] = ['name' => $item->name, 'unit_price' => $item->spokenUnitPrice()];
            }
        }

        return ['missing' => $missing, 'kept' => $kept, 'said' => $said];
    }

    /** Nová verze karty `$card` po změně jejích položek; když žádná nezbyla, karta se jen stáhne. */
    public function revise(ToolCall $call, ToolRun $run, Proposal $card): ToolOutcome
    {
        $outcome = $this->raise($call, $run, self::photoOf($card), self::itemsOf($card), self::saidOf($card));

        // Staženou kartu znovu stahovat nejde a Bára by dostala, že ji mezitím vyřídil řemeslník.
        return $outcome->text === self::EMPTY ? $this->cards->withdrawn($run, $card->status === ProposalStatus::Pending ? $card->id : null, self::EMPTY) ?? $outcome : $outcome;
    }

    /** Poslední karta fotky v jakémkoli stavu, kromě té, kterou založilo totéž volání `$run`. Volá se ve firmě tahu. */
    public static function last(string $photoId, ToolRun $run): ?Proposal
    {
        return self::cards()->where('idempotency_key', '!=', $run->idempotencyKey)->where('payload->command->input->photo_id', $photoId)->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    /** Čeká položka na potvrzení, na kartě fotky nebo na své vlastní? Volá se ve firmě tahu. */
    public static function waits(SubjectRef $subject, string $itemId): bool
    {
        return self::withItem($subject, $itemId)->where('status', ProposalStatus::Pending)->exists()
            || CommandCards::pending($subject, ConfirmPriceListItemCommand::NAME, ['item_id' => [$itemId]])->isNotEmpty();
    }

    /** Jak jsou na tom v ceníku položky karty `$card`, jako data pro model. Volá se ve firmě tahu. */
    public static function states(Proposal $card): string
    {
        return PriceListItem::query()->whereKey(self::itemsOf($card))->where('state', '!=', PriceListItemState::Retired)->orderBy('created_at')->orderBy('id')->get()
            ->map(fn (PriceListItem $item): array => ['name' => $item->name, 'unit_price' => $item->spokenUnitPrice(), 'state' => $item->state->value])
            ->toJson(StrictSchema::JSON_FLAGS);
    }

    /**
     * @param  list<string>  $itemIds
     * @return Collection<int, PriceListItem>
     */
    private static function unconfirmed(array $itemIds): Collection
    {
        return PriceListItem::query()->whereKey($itemIds)->where('state', PriceListItemState::Unconfirmed)->orderBy('created_at')->orderBy('id')->get();
    }

    /** @return list<string> položky na kartě */
    public static function itemsOf(Proposal $card): array
    {
        $items = data_get($card->payload, 'command.input.items');

        return array_values(array_filter(array_column(is_array($items) ? $items : [], 'item_id'), is_string(...)));
    }

    /**
     * {@see PhotoPrices::of()} ve firmě `$company`.
     *
     * @param  PhotoReading  $reading
     * @param  SaidPrices  $said
     * @return array{items: array<int, PricedLine>, missing: list<string>}
     *
     * @throws Rejection
     */
    private static function prices(string $company, array $reading, array $said): array
    {
        return CompanyContext::run($company, fn (): array => PhotoPrices::of($reading, $said));
    }

    /**
     * Podle čeho jsou ceny položek karty: s čím vznikla, u stažené pro nejasné ceny co drží důvod stažení.
     *
     * @return SaidPrices
     */
    private static function saidOf(Proposal $card): array
    {
        $said = ($card->withdrawal['reason'] ?? null) === UnclearPhotoPricesWithdrawal::NAME ? data_get($card->withdrawal, 'facts') : data_get($card->payload, 'command.input.said');
        $value = fn (string $field): ?string => is_string($found = data_get($said, $field)) ? $found : null;

        return ['price_basis' => $value(PhotoPrices::BASIS), 'vat_code' => $value(PhotoPrices::RATE)];
    }

    private static function photoOf(Proposal $card): string
    {
        $photo = data_get($card->payload, 'command.input.photo_id');

        return is_string($photo) ? $photo : '';
    }

    /** @return Builder<Proposal> */
    private static function withItem(SubjectRef $subject, string $itemId): Builder
    {
        return self::cards()->where('subject_type', $subject->type)->where('subject_id', $subject->id)
            ->whereJsonContains('payload->command->input->items', [['item_id' => $itemId]]);
    }

    /** @return Builder<Proposal> */
    private static function cards(): Builder
    {
        return Proposal::query()->where('type', ApprovalType::NAME)->where('payload->command->type', ConfirmPriceListItemsCommand::NAME);
    }
}
