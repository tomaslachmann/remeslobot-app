<?php

namespace Tests\Support\Assistant\BlindFake;

use RuntimeException;

/**
 * Seznam testů, které slepý fake zatím neprojdou (`tests/blind-fake-exceptions.json`: soubor testu → důvod
 * s `TODO(#N)`). Seznam se smí jen zkracovat; CI porovnává se základní větví
 * (`scripts/check-blind-fake-exceptions.ts`). Nový test na něj nepatří: má se opravit, nebo výslovně
 * říct `BlindFake::knows($id, 'důvod')`.
 */
final class Exemptions
{
    public const string FILE = 'tests/blind-fake-exceptions.json';

    /** @var array<string, string>|null */
    private static ?array $listed = null;

    /** Je soubor testu (cesta od `apps/api`) na seznamu? */
    public static function covers(string $testFile): bool
    {
        return isset(self::listed()[$testFile]);
    }

    /**
     * @return array<string, string>
     */
    public static function listed(): array
    {
        if (self::$listed === null) {
            $path = base_path(self::FILE);
            $list = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

            self::$listed = is_array($list) ? $list : throw new RuntimeException("{$path}: očekáván objekt souborů testů a důvodů.");
        }

        return self::$listed;
    }
}
