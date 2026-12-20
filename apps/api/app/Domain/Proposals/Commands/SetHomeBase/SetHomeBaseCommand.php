<?php

namespace App\Domain\Proposals\Commands\SetHomeBase;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Company\Actions\SetHomeBase;
use App\Domain\Company\HomeBase\HomeBase;
use App\Domain\Company\HomeBase\HomeBaseCheck;
use App\Domain\Company\HomeBase\MemberHomeBases;
use App\Domain\Geocoding\GeocodingStatus;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Subjects\SubjectRef;

/**
 * Karta „Zapsat výchozí místo?“ (#870, UC-6): odkud řemeslník vyjíždí, jak to řekl Báře. Po souhlasu místo zapíše
 * {@see SetHomeBase} za člena, který kartu schválil, takže cizí místo karta změnit nemůže. Geocoding zápis nevolá (běží
 * v transakci): ověřil ho nástroj `propose_home_base` před kartou ({@see MemberHomeBases::check()}) a výsledek je ve
 * vstupu: `place_id` jen u ověřeného místa, `unlocated_reason`, proč místo polohu nemá. Vstup nese i verzi členství, kterou
 * Bára viděla; novější zápis jinde proto zastaralou kartu nepřepíše, skončí konfliktem. Adresa je text, jak ji člen řekl
 * (kód jí nerozumí, ADR 0041), a patří jen jemu: zákazník ji nikdy nevidí. Bez podpisu zařízení (zakladatel 25. 11. 2026:
 * žádná operace seznámení nechce podpis).
 *
 * TODO(#296): vstup karty nese adresu člena (`proposals.payload`, vstup `RaiseProposal` v `action_invocations`); výmaz ji
 * musí smazat i tady (ADR 0040).
 */
final readonly class SetHomeBaseCommand implements ComposesText, LabelsKind
{
    public const string NAME = 'set_home_base';

    private const string CODE = 'invalid_payload';

    private const array FIELDS = ['expected_version', 'address', 'place_id', 'unlocated_reason'];

    /** Proč místo nemá polohu; jen stavy, ve kterých ověření proběhlo a nedalo místo. */
    private const array UNLOCATED = [GeocodingStatus::NotFound, GeocodingStatus::Unavailable];

    public function __construct(private Actions $actions) {}

    /** @return array<string, mixed> */
    public static function input(int $version, HomeBaseCheck $check): array
    {
        return ['expected_version' => $version, 'address' => $check->homeBase->address, 'place_id' => $check->homeBase->placeId, 'unlocated_reason' => $check->unlocatedReason()];
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'výchozí místo';
    }

    /** „Zapsat výchozí místo? Řevnice (na mapě nalezeno).“ */
    public function text(array $input): ?string
    {
        try {
            [$homeBase, , $reason] = self::values($input);
        } catch (Rejection) {
            return null;
        }
        $onMap = match (true) {
            $homeBase->placeId !== null => 'na mapě nalezeno',
            $reason === GeocodingStatus::NotFound => 'na mapě nenalezeno, zapíše se jen adresa',
            $reason === GeocodingStatus::Unavailable => 'mapa teď neodpovídá, zapíše se jen adresa',
            default => 'bez ověření na mapě',
        };

        return "Zapsat výchozí místo? {$homeBase->address} ({$onMap}).";
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        self::values($input);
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
            [$homeBase, $version, $reason] = self::values($command->input);
        } catch (Rejection $rejection) {
            return new Result(Outcome::Rejected, null, ['code' => $rejection->reasonCode], $rejection->getMessage());
        }
        $result = $this->actions->run($actor, new SetHomeBase($homeBase, $version), $command->idempotencyKey);

        // Stejný tvar výsledku jako `MemberHomeBases::confirm()`: Bára se podle důvodu rozhodne, jestli se doptat.
        return $result->ok() ? new Result($result->outcome, $result->invocationId, [...$result->data, 'unlocated_reason' => $reason?->value], $result->reason, $result->replayed) : $result;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: HomeBase, 1: int, 2: GeocodingStatus|null} místo, verze členství a proč nemá polohu
     *
     * @throws Rejection vstup nemá platný tvar
     */
    private static function values(array $input): array
    {
        PayloadFields::only($input, self::FIELDS, [], self::CODE);
        $placeId = PayloadFields::nullableText($input, 'place_id', self::CODE);
        $reason = PayloadFields::nullableText($input, 'unlocated_reason', self::CODE);
        $status = $reason === null ? null : GeocodingStatus::tryFrom($reason);
        if ($reason !== null && ! in_array($status, self::UNLOCATED, true) || $placeId !== null && $status !== null) {
            throw new Rejection(self::CODE, 'Důvod, proč místo nemá polohu, patří jen k místu bez odkazu na ověřené místo.');
        }

        return [(new HomeBase(PayloadFields::text($input, 'address', self::CODE), $placeId))->validated(), PayloadFields::count($input, 'expected_version', self::CODE), $status];
    }
}
