<?php

namespace Tests\Support\PHPStan;

use Closure;
use PhpParser\Node;
use PhpParser\Node\Stmt\Return_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;

/**
 * Metoda nesmí vrátit closure ani callable, který vyhodí kontrolovanou výjimku (`Rejection`):
 * návratový typ (`Closure`, `Closure(): T`) body vyhození nenese, takže volající, který ho předá dál
 * nebo zavolá, o odmítnutí neví a Scramble ho nedá do kontraktu (#207). Odmítnutí patří do metody,
 * kterou volající zavolá sám. Invokovatelný objekt jiný než `Closure` hlášen není: jeho typ
 * nese `__invoke` i s `@throws`, takže volající o odmítnutí ví.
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
        if ($node->expr === null || self::carriesThrows($scope->getType($node->expr))) {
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

    /** Objekt, který určitě není `Closure`: vyhození nese metoda `__invoke` jeho třídy. */
    private static function carriesThrows(Type $type): bool
    {
        return $type->isObject()->yes() && (new ObjectType(Closure::class))->isSuperTypeOf($type)->no();
    }
}
