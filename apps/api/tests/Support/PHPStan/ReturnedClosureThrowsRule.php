<?php

namespace Tests\Support\PHPStan;

use Closure;
use PhpParser\Node;
use PhpParser\Node\Stmt\Return_;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;

/**
 * Metoda nesmí vrátit closure ani callable, který vyhodí kontrolovanou výjimku (`Rejection`):
 * návratový typ (`Closure`, `Closure(): T`, `callable`, `mixed`) body vyhození nenese, takže volající,
 * který ho předá dál nebo zavolá, o odmítnutí neví a Scramble ho nedá do kontraktu (#207). Odmítnutí
 * patří do metody, kterou volající zavolá sám. Rozhoduje deklarovaný návratový typ, ne typ vraceného
 * výrazu: hlášena není jen metoda, jejíž návratový typ je určitě objekt jiný než `Closure`. Ten nese
 * `__invoke` i s `@throws`, takže volající o odmítnutí ví (tiché `__invoke` rozhraní hlídá
 * {@see CheckedThrowsCovarianceRule}).
 *
 * @implements Rule<Return_>
 */
final class ReturnedClosureThrowsRule implements Rule
{
    public function __construct(private readonly CheckedThrows $throws) {}

    public function getNodeType(): string
    {
        return Return_::class;
    }

    /** @return list<IdentifierRuleError> */
    public function processNode(Node $node, Scope $scope): array
    {
        $declared = self::declaredReturnType($scope);
        if ($node->expr === null || ($declared !== null && self::carriesThrows($declared))) {
            return [];
        }

        $errors = [];
        foreach ($this->throws->ofCallable($node->expr, $scope) as $class) {
            $errors[] = RuleErrorBuilder::message(sprintf(
                'Returned callable throws checked exception %s, but its return type cannot carry it to the caller.',
                $class,
            ))->identifier('throws.checkedInReturnedClosure')->build();
        }

        return $errors;
    }

    /** Návratový typ funkce, ze které `return` vrací (i closure); mimo funkci žádný. */
    private static function declaredReturnType(Scope $scope): ?Type
    {
        if ($scope->isInAnonymousFunction()) {
            return $scope->getAnonymousFunctionReturnType();
        }
        $function = $scope->getFunction();

        return $function === null ? null : ParametersAcceptorSelector::combineAcceptors($function->getVariants())->getReturnType();
    }

    /** Objekt, který určitě není `Closure`: vyhození nese metoda `__invoke` jeho třídy. */
    private static function carriesThrows(Type $type): bool
    {
        return $type->isObject()->yes() && (new ObjectType(Closure::class))->isSuperTypeOf($type)->no();
    }
}
