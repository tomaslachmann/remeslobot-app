<?php

namespace Tests\Support\PHPStan;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassMethodNode;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;

/**
 * Metoda aplikace nesmí v `@throws` uvést předka kontrolované výjimky (`\Exception`, `\RuntimeException`,
 * `\Throwable`): PHPStan by ho bral jako deklaraci odmítnutí, ale Scramble z něj kód ani status
 * odmítnutí nevyčte a do kontraktu by se nedostalo (#207). Platí i pro neveřejné metody, jinak by
 * odmítnutí schovaly veřejné, která je volá. Hlídá jen `@throws` napsané u metody samotné.
 *
 * @implements Rule<InClassMethodNode>
 */
final class WideThrowsRule implements Rule
{
    /**
     * @param  list<class-string>  $checked  `exceptions.checkedExceptionClasses`
     * @param  list<string>  $namespaces  kód aplikace (a vzorové třídy testu pravidla)
     */
    public function __construct(private readonly array $checked, private readonly array $namespaces) {}

    public function getNodeType(): string
    {
        return InClassMethodNode::class;
    }

    /** @return list<IdentifierRuleError> */
    public function processNode(Node $node, Scope $scope): array
    {
        $method = $node->getMethodReflection();
        $class = $node->getClassReflection()->getName();
        $inApp = array_filter($this->namespaces, fn (string $namespace) => str_starts_with($class, $namespace));
        // `@throws` zděděné z rozhraní vendoru (PSR deklaruje `\RuntimeException`) změnit nejde.
        $ownThrows = str_contains($node->getOriginalNode()->getDocComment()?->getText() ?? '', '@throws');
        if ($inApp === [] || ! $ownThrows) {
            return [];
        }

        $errors = [];
        foreach ($method->getThrowType()?->getObjectClassNames() ?? [] as $declared) {
            foreach ($this->checked as $checked) {
                if ($declared !== $checked && (new ObjectType($declared))->isSuperTypeOf(new ObjectType($checked))->yes()) {
                    $errors[] = RuleErrorBuilder::message(sprintf(
                        'Method %s::%s() declares @throws %s, which hides checked exception %s; declare the concrete rejection instead.',
                        $node->getClassReflection()->getDisplayName(),
                        $method->getName(),
                        $declared,
                        $checked,
                    ))->identifier('throws.widerThanChecked')->build();
                }
            }
        }

        return $errors;
    }
}
