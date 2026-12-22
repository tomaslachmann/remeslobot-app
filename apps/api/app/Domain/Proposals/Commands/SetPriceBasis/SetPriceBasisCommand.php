<?php

namespace App\Domain\Proposals\Commands\SetPriceBasis;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Company\Actions\SetPriceBasis;
use App\Domain\Company\Company;
use App\Domain\Documents\PriceBases\PriceBases;
use App\Domain\PriceList\PriceListItem;
use App\Domain\Proposals\Actions\WithdrawProposal;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\ConfirmPriceListItem\ConfirmPriceListItemCommand;
use App\Domain\Proposals\Commands\ConfirmPriceListItems\ConfirmPriceListItemsCommand;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\EditConfirmedPriceListItem\EditConfirmedPriceListItemCommand;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Approval\ApprovalCall;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\Approval\ComposedText;
use App\Domain\Proposals\Withdrawals\PriceBasis\PriceBasisWithdrawal;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * Karta „Brát ceny v ceníku jako ceny s DPH?“ (#526, story #524 UC-9): základ ceny firmy změní souhlas s Face ID
 * (zakladatel 25. 11. 2026: „U první položky (Doporučeno)“, změna kartou s Face ID). Vstup je nový základ a verze
 * firmy, kterou Bára viděla; firma změněná mezitím skončí konfliktem verze. Návrh, který by nešel provést (neplátce,
 * základ beze změny), nevznikne. Text karty skládá ze vstupu. Po změně stáhne čekající karty ceníku, které cenu říkají
 * podle starého základu.
 */
final readonly class SetPriceBasisCommand implements ComposesText, LabelsKind
{
    public const string NAME = 'set_price_basis';

    /** Příkazy karet, jejichž text říká cenu podle základu ({@see ConfirmPriceListItemCommand::spokenVat()}). */
    private const array SPOKEN_WITH_BASIS = [ConfirmPriceListItemCommand::NAME, ConfirmPriceListItemsCommand::NAME, EditConfirmedPriceListItemCommand::NAME];

    private const string ADDS_VAT = 'Čísla zůstanou stejná a DPH se k nim připočítá.';

    private const string INCLUDES_VAT = 'Čísla zůstanou stejná, DPH se k nim už nepřipočítá.';

    public function __construct(private Actions $actions) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'základ cen v ceníku';
    }

    /**
     * „Brát ceny v ceníku jako ceny s DPH? Čísla zůstanou stejná, DPH se k nim už nepřipočítá.“, u základu bez DPH
     * „Brát ceny v ceníku jako ceny bez DPH? Čísla zůstanou stejná a DPH se k nim připočítá.“ (rozhodnutí orchestrátora
     * v review #2113, schvaluje zakladatel).
     */
    public function text(array $input): ?string
    {
        $name = $input['price_basis'] ?? null;
        $basis = is_string($name) ? PriceBases::registered()->find($name) : null;

        return $basis === null ? null : sprintf('Brát ceny v ceníku jako ceny %s? %s', $basis->spoken(), $basis->excludesVat() ? self::ADDS_VAT : self::INCLUDES_VAT);
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['price_basis', 'expected_version'], [], 'invalid_payload');
        $version = PayloadFields::count($input, 'expected_version', 'invalid_payload');
        $basis = $input['price_basis'];
        if (! is_string($basis)) {
            throw new Rejection('invalid_payload', 'Základ ceny je jméno základu.');
        }
        $company = Company::current();
        if ($company->version !== $version) {
            throw new Rejection('stale_version', 'Firma se mezitím změnila.');
        }
        SetPriceBasis::assertApplies($company, $basis);
    }

    public function requiresSignature(): bool
    {
        return true;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::tradesman($command->companyId, $command->approvedBy);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        $result = $this->actions->run($actor, SetPriceBasis::fromApproved($command), $command->idempotencyKey, $command->signature);
        if ($result->ok()) {
            $this->withdrawSpokenWithOldBasis($command);
        }

        return $result;
    }

    /**
     * Stáhne čekající karty ceníku, které cenu říkají podle starého základu („… bez DPH, DPH 21 %?“): s novým základem
     * by řemeslník podepsal větu, která už neplatí. Stahuje za toho, kdo základ schválil, s důvodem
     * ({@see PriceBasisWithdrawal}): Bára to uvidí v jeho rozhovoru a kartu založí znovu s novým základem (review #2113
     * S1). Karta, kterou mezitím vyřídil, zůstane, jak je; souběh s kartou, která vzniká právě teď, hlídá zámek firmy ve
     * {@see ConfirmPriceListItemCommand::spokenVat()}. Karta, jejíž věta s novým základem platí dál (vznikla až po změně),
     * zůstane čekat (review #2113 L-A).
     */
    private function withdrawSpokenWithOldBasis(ApprovedCommand $command): void
    {
        CompanyContext::run($command->companyId, function () use ($command): void {
            $prices = PriceBases::registered()->get(Company::current()->price_basis)->spoken();
            $stale = Proposal::query()->where('type', ApprovalType::NAME)->where('status', ProposalStatus::Pending)
                ->whereIn('payload->command->type', self::SPOKEN_WITH_BASIS)->orderBy('created_at')->get();
            foreach ($stale as $card) {
                if (! self::saysOldBasis($card)) {
                    continue;
                }
                // Karta jedné položky nese `item_id`, karta fotky (#63) seznam `items`.
                $ids = array_filter([data_get($card->payload, 'command.input.item_id'), ...Arr::wrap(data_get($card->payload, 'command.input.items.*.item_id'))], fn (mixed $id): bool => is_string($id) && Str::isUuid($id));
                $names = PriceListItem::query()->whereKey($ids)->orderBy('created_at')->orderBy('id')->pluck('name')->implode(', ');
                $reason = PriceBasisWithdrawal::of($names === '' ? null : $names, $prices);
                $this->actions->run(Actor::assistantFor($command->companyId, $command->approvedBy), new WithdrawProposal($card->id, withdrawal: $reason), "{$command->idempotencyKey}:stale:{$card->id}");
            }
        });
    }

    /**
     * Text karty už neodpovídá tomu, co by její příkaz složil s novým základem (stejné pravidlo jako schválení). Kartu,
     * jejíž obsah nejde přečíst, stáhne taky, jako před L-A.
     */
    private static function saysOldBasis(Proposal $card): bool
    {
        try {
            $call = ApprovalCall::of($card->payload);
        } catch (Rejection) {
            return true;
        }
        $text = data_get($card->payload, 'text');

        return ComposedText::differs(is_string($text) ? $text : null, app(DeferredCommands::class)->get($call->name), $call->input);
    }
}
