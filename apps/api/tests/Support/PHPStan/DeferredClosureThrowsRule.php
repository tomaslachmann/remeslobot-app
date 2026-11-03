<?php

namespace Tests\Support\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ExtendedParameterReflection;
use PHPStan\Reflection\ParameterReflection;
use PHPStan\Reflection\ParametersAcceptor;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Closure ani jiný callable (first-class callable, closure z proměnné, pole, `Closure::fromCallable`)
 * předaný metodě, která ho podle PHPDocu zavolá až později, nesmí vyhodit kontrolovanou výjimku
 * (`Rejection`). PHPStan by ji volající metodě nepřičetl, `@throws` by nevyžadoval a Scramble by
 * odmítnutí nedal do kontraktu (#207). Body vyhození se čtou z typu argumentu, ne z jeho zápisu.
 * Pomocník, který callable volá hned, ho označí `@param-immediately-invoked-callable`; u metody
 * z vendoru (kolekce, `DB::transaction`) to nejde, tam se kód přepíše na pomocníka (`Transaction::run`),
 * nebo se odmítnutí chytí uvnitř. Když pravidlo parametr nepozná, hlásí: mlčení by díru schovalo.
 *
 * @implements Rule<CallLike>
 */
final class DeferredClosureThrowsRule implements Rule
{
    public function __construct(private readonly CheckedThrows $throws) {}

    public function getNodeType(): string
    {
        return CallLike::class;
    }

    /** @return list<IdentifierRuleError> */
    public function processNode(Node $node, Scope $scope): array
    {
        if ($node->isFirstClassCallable() || ! self::isMethodCall($node)) {
            return [];
        }

        $acceptor = self::acceptor($node, $scope);
        $errors = [];
        foreach ($node->getArgs() as $position => $arg) {
            $parameter = $acceptor === null ? null : self::parameter($acceptor, $arg, $position);
            if ($parameter instanceof ExtendedParameterReflection && $parameter->isImmediatelyInvokedCallable()->yes()) {
                continue;
            }
            foreach ($this->throws->ofCallable($arg->value, $scope) as $class) {
                $errors[$position.$class] = RuleErrorBuilder::message(sprintf(
                    'Callable passed to parameter %s throws checked exception %s, but the parameter is not @param-immediately-invoked-callable.',
                    $parameter === null ? '#'.($position + 1) : '$'.$parameter->getName(),
                    $class,
                ))->identifier('throws.checkedInDeferredClosure')->line($arg->getStartLine())->build();
            }
        }

        return array_values($errors);
    }

    /** Funkce PHPStan bere jako volané hned, pokud PHPDoc neříká jinak; řeší je sám. */
    private static function isMethodCall(CallLike $call): bool
    {
        return $call instanceof MethodCall || $call instanceof NullsafeMethodCall || $call instanceof StaticCall || $call instanceof New_;
    }

    private static function acceptor(CallLike $call, Scope $scope): ?ParametersAcceptor
    {
        $method = match (true) {
            $call instanceof MethodCall, $call instanceof NullsafeMethodCall => $call->name instanceof Identifier
                ? $scope->getMethodReflection($scope->getType($call->var), $call->name->toString()) : null,
            $call instanceof StaticCall => $call->name instanceof Identifier && $call->class instanceof Name
                ? $scope->getMethodReflection($scope->resolveTypeByName($call->class), $call->name->toString()) : null,
            $call instanceof New_ => $call->class instanceof Name
                ? $scope->getMethodReflection($scope->resolveTypeByName($call->class), '__construct') : null,
            default => null,
        };

        return $method === null ? null : ParametersAcceptorSelector::selectFromArgs($scope, $call->getArgs(), $method->getVariants());
    }

    private static function parameter(ParametersAcceptor $acceptor, Arg $arg, int $position): ?ParameterReflection
    {
        $parameters = $acceptor->getParameters();
        if ($arg->name !== null) {
            foreach ($parameters as $parameter) {
                if ($parameter->getName() === $arg->name->toString()) {
                    return $parameter;
                }
            }

            return null;
        }
        $last = $parameters === [] ? null : $parameters[count($parameters) - 1];

        return $parameters[$position] ?? ($last?->isVariadic() === true ? $last : null);
    }
}
