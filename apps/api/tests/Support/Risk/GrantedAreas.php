<?php

namespace Tests\Support\Risk;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Risk\AreaPermissions;

/**
 * Povolení oblastí v testu místo samostatnosti (#58) a dohod (#194): `$granted` řekne, jestli
 * řemeslník parťákovi oblast povolil, `$onlyFor` rozsah (jen pro jednoho zákazníka, `null` = pro
 * všechny), `$onlyType` typ akce (jen pro jeden typ, `null` = pro všechny). `$asked` si pamatuje, na které typy se brána ptala, `$scopes` pro kterého zákazníka.
 */
final class GrantedAreas implements AreaPermissions
{
    public static bool $granted = false;

    public static ?string $onlyFor = null;

    public static ?string $onlyType = null;

    /** @var list<string> */
    public static array $asked = [];

    /** @var list<string|null> */
    public static array $scopes = [];

    public static function install(bool $granted = false, ?string $onlyFor = null, ?string $onlyType = null): void
    {
        self::$granted = $granted;
        self::$onlyFor = $onlyFor;
        self::$onlyType = $onlyType;
        self::$asked = [];
        self::$scopes = [];
        app()->bind(AreaPermissions::class, self::class);
    }

    public function granted(Actor $actor, string $type, ?string $personId): bool
    {
        self::$asked[] = $type;
        self::$scopes[] = $personId;

        return self::$granted && (self::$onlyFor === null || self::$onlyFor === $personId) && (self::$onlyType === null || self::$onlyType === $type);
    }
}
