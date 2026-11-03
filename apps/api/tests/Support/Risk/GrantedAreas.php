<?php

namespace Tests\Support\Risk;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Risk\AreaPermissions;

/**
 * Povolení oblastí v testu místo samostatnosti (#58) a privilegií (#194): `$granted` řekne, jestli
 * řemeslník parťákovi oblast povolil; `$asked` si pamatuje, na které typy se brána ptala.
 */
final class GrantedAreas implements AreaPermissions
{
    public static bool $granted = false;

    /** @var list<string> */
    public static array $asked = [];

    public static function install(bool $granted = false): void
    {
        self::$granted = $granted;
        self::$asked = [];
        app()->bind(AreaPermissions::class, self::class);
    }

    public function granted(Actor $actor, string $type): bool
    {
        self::$asked[] = $type;

        return self::$granted;
    }
}
