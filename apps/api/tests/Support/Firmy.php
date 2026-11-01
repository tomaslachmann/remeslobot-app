<?php

namespace Tests\Support;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Actions\AddMember;
use App\Domain\Company\Actions\CreateCompany;
use App\Domain\Company\Company;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;

/**
 * Harness „dvě firmy“ pro testy izolace (definice hotovo: firma A proti ID firmy B).
 */
final class Firmy
{
    public static function vytvor(string $nazev): Company
    {
        $id = (string) Str::uuid7();
        app(Actions::class)->run(Actor::system($id), new CreateCompany(Str::slug($nazev).'-'.Str::lower(Str::random(4)), $nazev));

        return CompanyContext::run($id, fn () => Company::query()->findOrFail($id));
    }

    /**
     * @return array{Company, Company}
     */
    public static function dve(): array
    {
        return [self::vytvor('Hájek podlahy'), self::vytvor('Novák instalace')];
    }

    public static function clen(Company $firma, User $uzivatel, string $role = 'owner'): void
    {
        app(Actions::class)->run(Actor::system($firma->id), new AddMember($uzivatel->id, $role));
    }
}
