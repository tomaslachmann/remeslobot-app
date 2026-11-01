<?php

namespace Tests\Support;

use App\Domain\Company\Company;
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

        return CompanyContext::run($id, fn () => Company::query()->forceCreate([
            'id' => $id,
            'slug' => Str::slug($nazev).'-'.Str::lower(Str::random(4)),
            'name' => $nazev,
        ]));
    }

    /**
     * @return array{Company, Company}
     */
    public static function dve(): array
    {
        return [self::vytvor('Hájek podlahy'), self::vytvor('Novák instalace')];
    }
}
