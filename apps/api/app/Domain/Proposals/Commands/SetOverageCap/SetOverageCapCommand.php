<?php

namespace App\Domain\Proposals\Commands\SetOverageCap;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\PayloadForModel;
use App\Domain\Subscriptions\Actions\SetOverageCap;
use App\Domain\Subscriptions\Subscription;

/**
 * Karta „Změnit strop doplatku z 200 Kč na 300 Kč měsíčně?“ (#1637, story #82 UC-8): strop doplatku nad minuty v ceně
 * změní až souhlas s podpisem ({@see SetOverageCap}). Vstup je nový strop v haléřích a verze předplatného, kterou Bára
 * viděla; předplatné změněné mezitím skončí konfliktem verze. Návrh, který by nešel provést, nevznikne.
 */
final readonly class SetOverageCapCommand implements ComposesText, LabelsKind, PayloadForModel
{
    public const string NAME = 'set_overage_cap';

    public function __construct(private Actions $actions) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'strop doplatku';
    }

    public function text(array $input): ?string
    {
        $cap = $input['overage_cap'] ?? null;
        $subscription = Subscription::query()->first();
        if (! is_int($cap) || $subscription === null) {
            return null;
        }

        return sprintf('Změnit strop doplatku z %s na %s měsíčně?', SpokenAmount::of($subscription->overage_cap, $subscription->currency), SpokenAmount::of($cap, $subscription->currency));
    }

    /** Nový strop v korunách. */
    public function payloadForModel(array $payload): array
    {
        return SpokenAmount::fields($payload, ['overage_cap']);
    }

    /** @throws Rejection neplatný vstup, karta mimo rozhovor řemeslníka, zastaralá verze, odmítnutí {@see SetOverageCap::assertApplies()} */
    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['overage_cap', 'expected_version'], [], 'invalid_payload');
        $cap = PayloadFields::count($input, 'overage_cap', 'invalid_payload');
        $version = PayloadFields::count($input, 'expected_version', 'invalid_payload');
        if ($subject->type !== ConversationSubject::NAME) {
            throw new Rejection('invalid_subject', 'Strop doplatku patří do rozhovoru řemeslníka.');
        }
        $subscription = Subscription::query()->first() ?? throw new Rejection('subscription_missing', 'Firma nemá předplatné.');
        if ($subscription->version !== $version) {
            throw new Rejection('stale_version', 'Předplatné se mezitím změnilo.');
        }
        SetOverageCap::assertApplies($subscription, $cap);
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
        return $this->actions->run($actor, SetOverageCap::fromApproved($command), $command->idempotencyKey, $command->signature);
    }
}
