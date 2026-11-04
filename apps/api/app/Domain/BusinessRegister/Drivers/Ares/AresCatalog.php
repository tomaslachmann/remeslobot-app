<?php

namespace App\Domain\BusinessRegister\Drivers\Ares;

use App\Domain\BusinessRegister\EconomicActivity;
use App\Domain\BusinessRegister\LegalForm;

/**
 * Lokální snímek českých názvů z ARES REST API 1.4, číselníky PravniForma/res a CzNace/res,
 * stav 4. 11. 2026: https://ares.gov.cz/ekonomicke-subjekty-v-be/rest/v3/api-docs
 * Kódy zůstávají v odpovědi i tehdy, když v tomto snímku jejich název není.
 */
final class AresCatalog
{
    /** @var array<int|string, string>|null */
    private static ?array $legal = null;

    /** @var array<int|string, string>|null */
    private static ?array $activities = null;

    public static function legalForm(?LegalForm $form): ?string
    {
        if ($form === null) {
            return null;
        }
        self::$legal ??= self::load('legal-forms.json');

        return self::$legal[$form->value] ?? null;
    }

    /**
     * @param  mixed  $codes  ARES `czNace` (2025)
     * @return list<EconomicActivity>|null
     */
    public static function activities(mixed $codes): ?array
    {
        if (! is_array($codes) || ! array_is_list($codes)) {
            return null;
        }
        self::$activities ??= self::load('nace-2025.json');
        $items = [];
        foreach ($codes as $code) {
            if (! is_string($code) || $code === '') {
                continue;
            }
            $items[$code] = new EconomicActivity($code, self::$activities[$code] ?? null);
        }

        return array_values($items);
    }

    /** @return array<int|string, string> */
    private static function load(string $file): array
    {
        $json = file_get_contents(__DIR__.'/Catalog/'.$file);
        if ($json === false) {
            throw new \RuntimeException('Chybí číselník ARES.');
        }

        /** @var array<int|string, string> */
        return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }
}
