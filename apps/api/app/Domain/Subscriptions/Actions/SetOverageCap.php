<?php

namespace App\Domain\Subscriptions\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Company\CompanyRoles;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Subscriptions\Events\OverageCapChanged;
use App\Domain\Subscriptions\Subscription;

/**
 * Měsíční strop doplatku nad minuty v ceně (#1637, story #82 UC-8): kladná částka v haléřích, platí hned. Mění se jen
 * přes Báru kartou s podpisem, v Účtu je jen ke čtení (zakladatel 25. 11. 2026 v #82), proto akce vzniká jen ze
 * schváleného návrhu ({@see self::fromApproved()}). Jde o peníze: podpis chce vždy, i po povolení oblasti (bez
 * `GrantReplacesSignature`).
 *
 * TODO(#321): strop pod už utraceným doplatkem má platit až od příštího měsíce minut a karta to má říct. Doplatek zatím
 * nic nepočítá, takže utracený není nikdy a strop platí hned vždy.
 */
final readonly class SetOverageCap implements ConcernsNoCustomer, CustomerNever, ExpectsVersion, RequiresSignature, WithoutArea
{
    private function __construct(
        public int $overageCap,
        public int $expectedVersion,
        public string $approvedMessage,
    ) {}

    /** Vstup i podepsaná zpráva jsou z téhož návrhu, takže souhlas nejde přenést na jiný strop ani jinou firmu. */
    public static function fromApproved(ApprovedCommand $command): self
    {
        /** @var array{overage_cap: int, expected_version: int} $input */
        $input = $command->input;

        return new self($input['overage_cap'], $input['expected_version'], $command->signedMessage());
    }

    /**
     * Odmítne strop, který není kladný nebo už platí. Totéž ověří karta při vzniku.
     *
     * @throws Rejection `invalid_overage_cap`, `unchanged`
     */
    public static function assertApplies(Subscription $subscription, int $overageCap): void
    {
        if ($overageCap < 1) {
            throw new Rejection('invalid_overage_cap', 'Strop doplatku musí být kladná částka.');
        }
        if ($subscription->overage_cap === $overageCap) {
            throw new Rejection('unchanged', 'Strop doplatku už takový je.');
        }
    }

    /** @throws Rejection `owner_required` a odmítnutí {@see self::assertApplies()}; zastaralá verze je konflikt */
    public function handle(ActionContext $context): array
    {
        // Stejně jako ostatní nastavení předplatného ({@see ChooseBillingPeriod}).
        CompanyRoles::requireOwner($context);
        $subscription = LockedAggregate::find(Subscription::class, Subscription::query()->sole()->id);
        AggregateVersion::expect($subscription, $this->expectedVersion);
        self::assertApplies($subscription, $this->overageCap);

        AggregateVersion::advance($subscription, $this->expectedVersion);
        $subscription->update(['overage_cap' => $this->overageCap]);
        $context->record(OverageCapChanged::class, $subscription->id, ['overage_cap' => $subscription->overage_cap, 'version' => $subscription->version]);

        return ['overage_cap' => $subscription->overage_cap, 'version' => $subscription->version];
    }

    public function signedMessage(Actor $actor): string
    {
        return $this->approvedMessage;
    }
}
