<?php

namespace Tests\Support\Arch;

use App\Domain\Actions\Action;
use App\Domain\Actions\UserAction;
use ReflectionClass;

/**
 * Typy akcí aplikace pro architektonické testy: všechny akce a jedno místo pro výběr „akce nad
 * daty firmy“ pro třídy rizika (akce uživatele mění jen jeho data a třídu rizika nemají).
 */
final class ActionTypes
{
    /** @return list<class-string<Action>> */
    public static function company(): array
    {
        return array_values(array_filter(self::all(), fn (string $class) => ! is_subclass_of($class, UserAction::class)));
    }

    /** @return list<class-string<Action>> */
    public static function all(): array
    {
        return array_values(array_filter(PhpFiles::classesUnder('app'), fn (string $class) => class_exists($class)
            && is_subclass_of($class, Action::class)
            && ! (new ReflectionClass($class))->isAbstract() && ! (new ReflectionClass($class))->isInterface()));
    }
}
