<?php

namespace Tests\Support\Risk;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Risk\AreaPermissions;
use App\Domain\Actions\Targets\Effect;
use App\Domain\Assistant\Tools\WriteCustomer\InitiatedText;
use App\Domain\People\Person;
use App\Domain\Rules\ScopeCustomer;

/**
 * Povolení oblastí v testu místo samostatnosti (#58) a dohod (#194): `$granted` řekne, jestli
 * řemeslník parťákovi oblast povolil, `$onlyFor` rozsah (jen pro jednoho zákazníka, `null` = pro
 * všechny), `$onlyType` typ akce (jen pro jeden typ, `null` = pro všechny). `$asked` si pamatuje, na které typy se brána ptala, `$scopes` pro kterého zákazníka.
 * `$messages` zastupuje výchozí dohodu nové firmy o zprávách, které Bára zahajuje sama (#2023): vlastní text
 * ({@see InitiatedText}) povolí bez ohledu na ostatní nastavení, dokud ji test výslovně nevypne; ptaní se na něj nezapisuje.
 */
final class GrantedAreas implements AreaPermissions
{
    public static bool $granted = false;

    public static ?string $onlyFor = null;

    public static ?string $onlyType = null;

    public static bool $messages = true;

    /** @var list<string> */
    public static array $asked = [];

    /** @var list<string|null> */
    public static array $scopes = [];

    public static function install(bool $granted = false, ?string $onlyFor = null, ?string $onlyType = null, bool $messages = true): void
    {
        self::$granted = $granted;
        self::$messages = $messages;
        self::$onlyFor = $onlyFor;
        self::$onlyType = $onlyType;
        self::$asked = [];
        self::$scopes = [];
        app()->bind(AreaPermissions::class, self::class);
    }

    public function granted(Actor $actor, string $type, array $targets, Effect $effect = Effect::Internal): bool
    {
        // Zákazník, o kterém brána rozhoduje: člověk mezi cíli úkonu, u jiného cíle (zakázka) jeho zákazník z databáze.
        $target = $targets[0] ?? null;
        $personId = $target === null || $target->entity->type === Person::ENTITY ? $target?->entity->id : app(ScopeCustomer::class)->of($target->entity->type, $target->entity->id);
        if ($type === InitiatedText::class) {
            return self::$messages;
        }
        self::$asked[] = $type;
        self::$scopes[] = $personId;

        return self::$granted && (self::$onlyFor === null || self::$onlyFor === $personId) && (self::$onlyType === null || self::$onlyType === $type);
    }
}
