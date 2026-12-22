<?php

namespace App\Domain\Assistant\Tools\ReadPriceList;

use App\Domain\Actions\Actions;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemState;
use App\Domain\Proposals\Actions\WithdrawProposal;
use App\Domain\Proposals\Commands\ConfirmPriceListItem\ConfirmPriceListItemCommand;
use App\Domain\Proposals\Commands\ConfirmPriceListItems\ConfirmPriceListItemsCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Withdrawals\PriceBasis\PriceBasisWithdrawal;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\Builder;

/**
 * Jedna karta položek z jedné fotky (#63, {@see ConfirmPriceListItemsCommand}) pro nástroje Báry: přečtení fotky ji
 * založí, oprava a vyřazení jedné položky větou ji nahradí novou verzí ({@see CommandCards}, podle `photo_id`), nikdy
 * nezaloží vedle ní samostatnou kartu položky. Obsah je vždy aktuální stav položek, které jsou pořád nepotvrzené.
 */
final readonly class PhotoItemsCard
{
    /** TODO(#746): text pro model bez evalu. */
    public const string EMPTY = 'Z fotky už na potvrzení nečeká žádná položka.';

    private const string FAILED = 'Návrh nešel založit';

    private const array REPLACING = ['photo_id'];

    public function __construct(private CommandCards $cards, private ConfirmPriceListItemsCommand $command, private Actions $actions) {}

    /**
     * Karta položek `$itemIds` z fotky `$photoId`; čekající kartu téže fotky nahradí, stejná zůstane.
     *
     * @param  list<string>  $itemIds
     */
    public function raise(ToolCall $call, ToolRun $run, string $photoId, array $itemIds): ToolOutcome
    {
        return $this->cards->raise($call, $run, function () use ($run, $photoId, $itemIds): Deferral|ToolOutcome {
            $items = PriceListItem::query()->whereKey($itemIds)->where('state', PriceListItemState::Unconfirmed)->get()->keyBy('id');
            $entries = [];
            foreach (array_unique($itemIds) as $id) {
                $item = $items->get($id);
                if ($item !== null) {
                    $entries[] = ['item_id' => $item->id, 'expected_version' => $item->version, 'vat_code' => $item->vat_code];
                }
            }
            if ($entries === []) {
                return new ToolOutcome(self::EMPTY);
            }
            $input = ['photo_id' => $photoId, 'items' => $entries];

            return new Deferral(app(TurnSubjects::class)->proposalSubjectOf($run->turn), (string) $this->command->text($input), new CommandCall(ConfirmPriceListItemsCommand::NAME, $input));
        }, self::FAILED, self::REPLACING, cardInResult: true);
    }

    /**
     * Karta fotky, na které položka `$itemId` čeká; i stažená, když ji stáhlo totéž volání a přerušení mu nedalo založit novou,
     * nebo ji stáhla změna základu cen (položky se pak potvrdí zase společně, ne každá zvlášť). `null`, když položka na
     * žádné není a platí pro ni samostatná karta.
     */
    public function holding(ToolRun $run, string $itemId): ?Proposal
    {
        return CompanyContext::run($run->turn->companyId, function () use ($run, $itemId): ?Proposal {
            $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
            $card = self::withItem($subject, $itemId)->whereIn('status', [ProposalStatus::Pending, ProposalStatus::Withdrawn])->orderByDesc('created_at')->orderByDesc('id')->first();
            if ($card === null || $card->status === ProposalStatus::Pending || ($card->withdrawal['reason'] ?? null) === PriceBasisWithdrawal::NAME) {
                return $card;
            }

            $own = array_filter(['replaces', 'withdraws'], fn (string $step): bool => $this->actions->completed($run->actor(), WithdrawProposal::class, "{$run->idempotencyKey}:{$step}:{$card->id}") !== null);

            return $own === [] ? null : $card;
        });
    }

    /** Nová verze karty `$card` po změně jejích položek; když žádná nezbyla, karta se jen stáhne. */
    public function revise(ToolCall $call, ToolRun $run, Proposal $card): ToolOutcome
    {
        $outcome = $this->raise($call, $run, self::photoOf($card), self::itemsOf($card));

        return $outcome->text === self::EMPTY ? $this->cards->withdrawn($run, $card->id, self::EMPTY) ?? $outcome : $outcome;
    }

    /** Poslední karta fotky v jakémkoli stavu. Volá se ve firmě tahu. */
    public static function last(string $photoId): ?Proposal
    {
        return self::cards()->where('payload->command->input->photo_id', $photoId)->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    /** Čeká položka na potvrzení, na kartě fotky nebo na své vlastní? Volá se ve firmě tahu. */
    public static function waits(SubjectRef $subject, string $itemId): bool
    {
        return self::withItem($subject, $itemId)->where('status', ProposalStatus::Pending)->exists()
            || CommandCards::pending($subject, ConfirmPriceListItemCommand::NAME, ['item_id' => [$itemId]])->isNotEmpty();
    }

    /** @return list<string> položky na kartě */
    public static function itemsOf(Proposal $card): array
    {
        $items = data_get($card->payload, 'command.input.items');

        return array_values(array_filter(array_column(is_array($items) ? $items : [], 'item_id'), is_string(...)));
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
