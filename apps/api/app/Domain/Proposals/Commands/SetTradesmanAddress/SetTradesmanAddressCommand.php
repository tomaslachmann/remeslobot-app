<?php

namespace App\Domain\Proposals\Commands\SetTradesmanAddress;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Company\Actions\SetTradesmanAddress;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Subjects\SubjectRef;

/**
 * Karta „Budeme si tykat?“ / „Budeme si vykat?“ (#1646, UC-3): jak parťák oslovuje řemeslníka, který to řekl. Čí oslovení to je, ve vstupu
 * není: zapíše ho člen, který kartu schválil ({@see SetTradesmanAddress}), takže cizí oslovení karta změnit nemůže.
 * Vstup nese jen výsledné oslovení, bez verze členství ({@see SetTradesmanAddress}). Bez podpisu zařízení (zakladatel 25. 11. 2026:
 * žádná operace seznámení nechce podpis). Mění se jen to, jak mluví parťák; texty aplikace tykají dál.
 */
final readonly class SetTradesmanAddressCommand implements ComposesText, LabelsKind
{
    public const string NAME = 'set_tradesman_address';

    private const array FIELDS = ['address'];

    public function __construct(private Actions $actions) {}

    /** @return array<string, mixed> */
    public static function input(TradesmanAddress $address): array
    {
        return ['address' => $address->value];
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'oslovení';
    }

    public function text(array $input): ?string
    {
        try {
            return self::address($input)->pick('Budeme si tykat?', 'Budeme si vykat?');
        } catch (Rejection) {
            return null;
        }
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        self::address($input);
    }

    public function requiresSignature(): bool
    {
        return false;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::tradesman($command->companyId, $command->approvedBy);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        try {
            $address = self::address($command->input);
        } catch (Rejection $rejection) {
            return new Result(Outcome::Rejected, null, ['code' => $rejection->reasonCode], $rejection->getMessage());
        }

        return $this->actions->run($actor, new SetTradesmanAddress($address), $command->idempotencyKey);
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws Rejection vstup nemá platný tvar
     */
    private static function address(array $input): TradesmanAddress
    {
        PayloadFields::only($input, self::FIELDS, [], 'invalid_payload');

        return TradesmanAddress::tryFrom(is_string($input['address'] ?? null) ? $input['address'] : '') ?? throw new Rejection('invalid_payload', 'Oslovení je tykání (informal), nebo vykání (formal).');
    }
}
