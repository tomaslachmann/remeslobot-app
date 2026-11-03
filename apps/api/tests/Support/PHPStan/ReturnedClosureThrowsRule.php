<?php

namespace Tests\Support\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Stmt\Return_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Metoda nesmí vrátit closure ani callable, který vyhodí kontrolovanou výjimku (`Rejection`):
 * návratový typ (`Closure`, `Closure(): T`) body vyhození nenese, takže volající, který ho předá dál
 * nebo zavolá, o odmítnutí neví a Scramble ho nedá do kontraktu (#207). Odmítnutí patří do metody,
 * kterou volající zavolá sám.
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
        $errors = [];
        foreach ($node->expr === null ? [] : $this->throws->ofCallable($node->expr, $scope) as $class) {
            $errors[] = RuleErrorBuilder::message(sprintf(
                'Returned callable throws checked exception %s, but its return type cannot carry it to the caller.',
                $class,
            ))->identifier('throws.checkedInReturnedClosure')->build();
        }

        return $errors;
    }
}
