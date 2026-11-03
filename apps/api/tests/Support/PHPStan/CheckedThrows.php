<?php

namespace Tests\Support\PHPStan;

use PhpParser\Node\Expr;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Exceptions\ExceptionTypeResolver;

/** Kontrolované výjimky, které výraz vyhodí, když je callable (podle typu, ne podle zápisu). */
final class CheckedThrows
{
    public function __construct(private readonly ExceptionTypeResolver $exceptions) {}

    /** @return list<string> */
    public function ofCallable(Expr $expr, Scope $scope): array
    {
        $type = $scope->getType($expr);
        if (! $type->isCallable()->yes()) {
            return [];
        }

        $classes = [];
        foreach ($type->getCallableParametersAcceptors($scope) as $callable) {
            foreach ($callable->getThrowPoints() as $point) {
                // Body vyhození callable jiné API než SimpleThrowPoint nenabízí; jde o testovací pravidlo
                // a změnu API hlásí CheckedExceptionsTest.
                // @phpstan-ignore phpstanApi.method
                foreach ($point->getType()->getObjectClassNames() as $class) {
                    if ($this->exceptions->isCheckedException($class, $scope)) {
                        $classes[] = $class;
                    }
                }
            }
        }

        return array_values(array_unique($classes));
    }
}
