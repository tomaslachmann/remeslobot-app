<?php

namespace Tests\Support\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\Closure;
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
use PHPStan\Rules\Exceptions\ExceptionTypeResolver;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ClosureType;

/**
 * Closure předaná metodě, která ji podle PHPDocu zavolá až později, nesmí vyhodit kontrolovanou
 * výjimku (`Rejection`). PHPStan by ji volající metodě nepřičetl, `@throws` by nevyžadoval
 * a Scramble by odmítnutí nedal do kontraktu (#207). Pomocník, který closure volá hned, ji označí
 * `@param-immediately-invoked-callable`; u metody z vendoru (kolekce, `DB::transaction`) to nejde,
 * tam se kód přepíše bez closure, nebo se odmítnutí chytí uvnitř ní.
 *
 * @implements Rule<CallLike>
 */
final class DeferredClosureThrowsRule implements Rule
{
    public function __construct(private readonly ExceptionTypeResolver $exceptions) {}

    public function getNodeType(): string
    {
        return CallLike::class;
    }

    /** @return list<IdentifierRuleError> */
    public function processNode(Node $node, Scope $scope): array
    {
        $closures = array_filter($node->isFirstClassCallable() ? [] : $node->getArgs(), fn (Arg $arg) => $arg->value instanceof Closure || $arg->value instanceof ArrowFunction);
        $acceptor = $closures === [] ? null : self::acceptor($node, $scope);
        if ($acceptor === null) {
            return [];
        }

        $errors = [];
        foreach ($closures as $position => $arg) {
            $parameter = self::parameter($acceptor, $arg, $position);
            $type = $scope->getType($arg->value);
            if (! $parameter instanceof ExtendedParameterReflection || $parameter->isImmediatelyInvokedCallable()->yes() || ! $type instanceof ClosureType) {
                continue;
            }
            foreach ($type->getThrowPoints() as $point) {
                // Body vyhození closure jiné API než SimpleThrowPoint nenabízí; jde o testovací pravidlo, ne o produkční kód.
                // @phpstan-ignore phpstanApi.method, phpstanApi.method
                foreach ($point->isExplicit() ? $point->getType()->getObjectClassNames() : [] as $class) {
                    if ($this->exceptions->isCheckedException($class, $scope)) {
                        $errors[] = RuleErrorBuilder::message(sprintf(
                            'Closure passed to parameter $%s throws checked exception %s, but the parameter is not @param-immediately-invoked-callable.',
                            $parameter->getName(),
                            $class,
                        ))->identifier('throws.checkedInDeferredClosure')->line($arg->getStartLine())->build();
                    }
                }
            }
        }

        return array_values(array_unique($errors, SORT_REGULAR));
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
            // Funkce PHPStan bere jako volané hned, pokud PHPDoc neříká jinak; řeší je sám.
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
