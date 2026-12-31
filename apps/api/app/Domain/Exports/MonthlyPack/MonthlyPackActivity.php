<?php

namespace App\Domain\Exports\MonthlyPack;

use App\Domain\Actions\Targets\Effect;
use App\Domain\Actions\Targets\Relation;
use App\Domain\Actions\Targets\Target;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Exports\Actions\SharePack;
use App\Domain\Exports\Messages\Accountants;
use App\Domain\People\Person;
use App\Domain\People\PersonCustomer;
use App\Domain\Rules\Activities\SpokenActivity;
use App\Domain\Rules\Authorization\Act;
use App\Domain\Rules\Authorization\TypeAuthorization;
use LogicException;

/**
 * Činnost „podklady pro účetní každý měsíc“ (#2538): sama od sebe je skládá a nabízí nebo posílá `ScheduledMonthlyPack`.
 * Vypnout ji chce třeba ten, kdo je v paušální dani.
 */
final readonly class MonthlyPackActivity implements SpokenActivity
{
    public const string NAME = 'accountant_pack';

    public function name(): string
    {
        return self::NAME;
    }

    public function action(): string
    {
        return SharePack::class;
    }

    /** Znění vybral zakladatel 30. 12. 2026: „Chystej / nechystej (Recommended)“. */
    public function sentence(bool $enabled): string
    {
        return $enabled ? 'Podklady pro účetní chystej každý měsíc.' : 'Podklady pro účetní nechystej.';
    }

    /** Znění zakladatel 31. 12. 2026; {@see self::endedOff()} 30. 12. 2026. */
    public function staysOff(bool $agreed): string
    {
        return 'Podklady pro účetní ale dál chystat nebudu.'.($agreed ? ' Máme domluveno, že je nepřipravuju.' : '');
    }

    public function endedOff(TradesmanAddress $address): string
    {
        return $address->pick('Dohodu zruším. Podklady začnu automaticky chystat, až mi řekneš.', 'Dohodu zruším. Podklady začnu automaticky chystat, až mi řeknete.');
    }

    public function does(TradesmanAddress $address): string
    {
        return 'Každý měsíc připravím podklady pro účetní.';
    }

    /** Komu by balík šel ({@see SharePack::targets()}); dokud účetní zapsaná není, rozhodují dohody celé firmy. */
    public function acts(): array
    {
        $recipients = array_map(fn (Person $accountant): array => [new Target(Person::ref(PersonCustomer::of($accountant->id)), Relation::Recipient)], Accountants::all());

        return array_map(
            fn (array $targets): Act => app(TypeAuthorization::class)->act(SharePack::class, $targets, Effect::Outward) ?? throw new LogicException('Odeslání balíku nemá oblast.'),
            $recipients === [] ? [[]] : $recipients,
        );
    }

    public function actsAlone(TradesmanAddress $address): string
    {
        return $address->pick('Balík jí pošlu bez tvého potvrzení.', 'Balík jí pošlu bez vašeho potvrzení.');
    }

    /** Zakladatel 31. 12. 2026: „Řemeslník musí vědět, kdy ho Bára navzdory dohodě upozorní.“ */
    public function staysSilent(TradesmanAddress $address): string
    {
        return $address->pick('Ozvu se ti jen tehdy, když balík nepůjde připravit nebo odeslat, nedorazí nebo v něm bude něco chybět.', 'Ozvu se vám jen tehdy, když balík nepůjde připravit nebo odeslat, nedorazí nebo v něm bude něco chybět.');
    }
}
