<?php

namespace Tests\Support\PHPStan;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassMethodNode;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Rules\Exceptions\ExceptionTypeResolver;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;

/**
 * Kontrolovanou výjimku (`Rejection`) smí metoda vyhodit, jen když ji deklaruje i rodič nebo
 * rozhraní, které implementuje. Volající přes rozhraní registru by jinak o odmítnutí nevěděl
 * a Scramble by ho nedal do kontraktu (#207). Vestavěná kontrola kovariance PHPStanu bere
 * rodiče bez `@throws` jako „vyhodí cokoli“, proto tuhle díru nechytí.
 *
 * @implements Rule<InClassMethodNode>
 */
final class CheckedThrowsCovarianceRule implements Rule
{
    public function __construct(private readonly ExceptionTypeResolver $exceptions) {}

    public function getNodeType(): string
    {
        return InClassMethodNode::class;
    }

    /** @return list<IdentifierRuleError> */
    public function processNode(Node $node, Scope $scope): array
    {
        $method = $node->getMethodReflection();
        $thrown = $method->getThrowType()?->getObjectClassNames() ?? [];
        $checked = array_unique(array_filter($thrown, fn (string $class) => $this->exceptions->isCheckedException($class, $scope)));
        if ($checked === [] || $method->getName() === '__construct') {
            return [];
        }

        $errors = [];
        foreach (self::parents($node->getClassReflection(), $method->getName()) as $parent) {
            $declared = $parent->getThrowType();
            foreach ($checked as $class) {
                if ($declared !== null && $declared->isSuperTypeOf(new ObjectType($class))->yes()) {
                    continue;
                }
                $errors[] = RuleErrorBuilder::message(sprintf(
                    'Method %s::%s() throws checked exception %s, but parent method %s::%s() does not declare it in @throws.',
                    $node->getClassReflection()->getDisplayName(),
                    $method->getName(),
                    $class,
                    $parent->getDeclaringClass()->getDisplayName(),
                    $parent->getName(),
                ))->identifier('throws.checkedNotInParent')->build();
            }
        }

        return $errors;
    }

    /**
     * Metody předků a rozhraní, každá jednou (rozhraní zděděné přes jiné rozhraní taky).
     *
     * @return array<string, ExtendedMethodReflection>
     */
    private static function parents(ClassReflection $class, string $name): array
    {
        $parents = [];
        foreach ([...$class->getInterfaces(), ...$class->getParents()] as $ancestor) {
            if ($ancestor->hasNativeMethod($name)) {
                $method = $ancestor->getNativeMethod($name);
                $parents[$method->getDeclaringClass()->getName()] = $method;
            }
        }

        return $parents;
    }
}
