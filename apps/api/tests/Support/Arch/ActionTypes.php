<?php

namespace Tests\Support\Arch;

use App\Domain\Actions\Action;
use App\Domain\Actions\UserAction;
use ReflectionClass;

/**
 * Typy akcí aplikace pro testy tříd rizika: jedno místo pro výběr „akce nad daty firmy“ (akce
 * uživatele mění jen jeho data a třídu rizika nemají).
 */
final class ActionTypes
{
    /** @return list<class-string<Action>> */
    public static function company(): array
    {
        return array_values(array_filter(PhpFiles::classesUnder('app'), fn (string $class) => class_exists($class)
            && is_subclass_of($class, Action::class) && ! is_subclass_of($class, UserAction::class)
            && ! (new ReflectionClass($class))->isAbstract() && ! (new ReflectionClass($class))->isInterface()));
    }
}
