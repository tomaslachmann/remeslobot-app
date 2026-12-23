<?php

namespace Tests\Support\Exports;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\CostOrigin;
use App\Domain\Exports\Actions\StartExport;
use App\Domain\Exports\BuildExport;
use App\Domain\Exports\Kinds\AccountantPack\AccountantPack;
use App\Domain\People\Actions\AddPersonIdentifier;
use App\Domain\People\Roles\PersonRole;
use App\Support\Time\LocalDate;
use Tests\Support\People;
use Tests\Support\Proposals;

/** Balík pro účetní a účetní v testech jeho poslání (#1626). */
final class AccountantPacks
{
    /** Účetní firmy s telefonem a e-mailem (`null` = bez e-mailu); vrátí její ID. */
    public static function accountant(Company $company, ?string $address = 'jana@ucto.cz', string $name = 'Jana Účetní', string $phone = '+420602555111'): string
    {
        $person = People::create($company, $name, $phone, [PersonRole::Accountant]);
        if ($address !== null) {
            expect(People::run($company, new AddPersonIdentifier($person, 'email', $address))->ok())->toBeTrue();
        }

        return $person;
    }

    /** Náklad firmy z října 2026 (nebo ze dne `$date`), ať má balík toho měsíce co nést. */
    public static function cost(Company $company, string $date = '2026-10-02'): void
    {
        app(Actions::class)->run(self::owner($company), new RecordCost(CostOrigin::Spoken, null, null, null, $date, 20005, 'CZK', null, [], 'Parkovné'));
    }

    /** Hotový export firmy za říjen 2026 (nebo měsíc `$month`) s jedním nákladem; bez `$month` export všech dat. */
    public static function ready(Company $company, ?string $month = '2026-10-01', string $kind = AccountantPack::NAME): string
    {
        self::cost($company, substr($month ?? '2026-10-01', 0, 8).'02');
        $started = app(Actions::class)->run(self::owner($company), new StartExport($kind, $month === null ? null : LocalDate::fromString($month)));
        expect($started->ok())->toBeTrue((string) $started->reason);
        $export = (string) $started->data['export_id'];
        self::build($company, $export);

        return $export;
    }

    /** Fronta exportů složí export `$export`. */
    public static function build(Company $company, string $export): void
    {
        app()->call([new BuildExport($company->id, $export), 'handle']);
    }

    private static function owner(Company $company): Actor
    {
        return Actor::tradesman($company->id, Proposals::tradesman($company));
    }
}
