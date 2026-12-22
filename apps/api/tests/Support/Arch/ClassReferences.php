<?php

namespace Tests\Support\Arch;

use PhpToken;

/**
 * Odkazy na třídy v kódu jednoho souboru, přeložené na plná jména podle `namespace` a `use`
 * (i relativní `Fake\FakeDriver`, alias a skupinový import). Čte tokeny, takže komentáře
 * nevidí; z řetězců jen ten, který je celý plným jménem třídy (`app('App\Domain\…')`).
 * Jména, která třídou nejsou (`self`, `true`, konstanty), přeloží taky:
 * volající si z výsledku vybere třídy, které hledá.
 */
final class ClassReferences
{
    /** `X::NAME` jako hodnota: jméno varianty se uloží nebo předá registru. */
    public const string NAME = 'name';

    /** `X::NAME` v porovnání, v rameni `match`, v `case`, v `in_array` nebo jako klíč pole: větvení podle druhu. */
    public const string COMPARED = 'compared';

    /** Třída v `extends` nebo `implements`. */
    public const string DECLARED = 'declared';

    /** Cokoli jiného: `new`, `::class`, `instanceof`, typ parametru, statické volání, řetězec s plným jménem třídy. */
    public const string USED = 'used';

    /** Import `use` na úrovni souboru; sám o sobě nic nedělá, ale jméno třídy do souboru přivádí. */
    public const string IMPORTED = 'imported';

    private const array NAMES = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE];

    private const array COMPARISONS = [T_IS_IDENTICAL, T_IS_NOT_IDENTICAL, T_IS_EQUAL, T_IS_NOT_EQUAL];

    private const array SEARCHES = ['in_array', 'array_search'];

    /** Řetězec, který je celý plným jménem třídy aplikace (identifikátor v kódu, ne text). */
    private const string CLASS_STRING = '~^\\\\?(App(?:\\\\[A-Za-z_]\w*)+)$~i';

    /**
     * @return list<array{class: string, use: string}>
     */
    public static function in(string $code): array
    {
        $tokens = array_values(array_filter(
            PhpToken::tokenize($code),
            fn (PhpToken $token) => ! $token->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT]),
        ));
        $namespace = '';
        $imports = [];
        $depth = 0;
        $declaring = false;
        $references = [];

        for ($index = 0; $index < count($tokens); $index++) {
            $token = $tokens[$index];
            $next = $tokens[$index + 1] ?? null;

            if ($token->is(['{', '}', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth += $token->is('}') ? -1 : 1;
                $declaring = false;
            } elseif ($token->is(T_NAMESPACE) && $next?->is(self::NAMES)) {
                $namespace = $next->text;
                $index++;
            } elseif ($token->is(T_USE) && $depth === 0 && ! $next?->is('(')) {
                // Import na úrovni souboru; `use` traitu ve třídě a `use` uzávěru jím nejsou.
                $known = $imports;
                $index = self::import($tokens, $index + 1, $imports);

                foreach (array_diff_key($imports, $known) as $class) {
                    $references[] = ['class' => $class, 'use' => self::IMPORTED];
                }
            } elseif ($token->is([T_EXTENDS, T_IMPLEMENTS])) {
                $declaring = true;
            } elseif ($token->is(T_CONSTANT_ENCAPSED_STRING)) {
                $value = str_replace('\\\\', '\\', substr($token->text, 1, -1));

                if (preg_match(self::CLASS_STRING, $value, $match) === 1) {
                    $references[] = ['class' => $match[1], 'use' => self::USED];
                }
            } elseif ($token->is(self::NAMES) && ! self::isMember($tokens, $index)) {
                $references[] = [
                    'class' => self::resolve($token, $namespace, $imports),
                    'use' => $declaring ? self::DECLARED : self::useOf($tokens, $index),
                ];
            }
        }

        return $references;
    }

    /**
     * Jméno, které třídou být nemůže: člen objektu nebo třídy, jméno funkce, konstanty (`const NAME =`, ne její typ)
     * a případu enumu (`case Phone;`).
     *
     * @param  list<PhpToken>  $tokens
     */
    private static function isMember(array $tokens, int $index): bool
    {
        $previous = $tokens[$index - 1] ?? null;
        $next = $tokens[$index + 1] ?? null;

        return $previous?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION]) === true
            || ($previous?->is(T_CONST) === true && $next?->is('=') === true)
            || ($previous?->is(T_CASE) === true && $next?->is([';', '=']) === true);
    }

    /**
     * Přečte jeden příkaz `use` (i skupinový a s aliasy) a vrátí index jeho středníku.
     *
     * @param  list<PhpToken>  $tokens
     * @param  array<string, string>  $imports  alias malými písmeny => plné jméno
     */
    private static function import(array $tokens, int $index, array &$imports): int
    {
        $classes = ! $tokens[$index]->is([T_FUNCTION, T_CONST]);
        $prefix = '';
        $name = null;
        $alias = null;
        $commit = function () use (&$imports, &$name, &$alias, $classes): void {
            if ($classes && $name !== null) {
                $imports[strtolower($alias ?? basename(str_replace('\\', '/', $name)))] = ltrim($name, '\\');
            }

            [$name, $alias] = [null, null];
        };

        for (; isset($tokens[$index]) && ! $tokens[$index]->is(';'); $index++) {
            $token = $tokens[$index];

            if ($token->is(T_AS)) {
                $alias = $tokens[++$index]->text;
            } elseif ($token->is(self::NAMES)) {
                $name = $prefix.$token->text;
            } elseif ($token->is(T_NS_SEPARATOR)) {
                [$prefix, $name] = ["{$name}\\", null];
            } elseif ($token->is([',', '}'])) {
                $commit();
                $prefix = $token->is('}') ? '' : $prefix;
            }
        }

        $commit();

        return $index;
    }

    /** @param  array<string, string>  $imports */
    private static function resolve(PhpToken $token, string $namespace, array $imports): string
    {
        if ($token->is(T_NAME_FULLY_QUALIFIED)) {
            return ltrim($token->text, '\\');
        }

        $name = $token->is(T_NAME_RELATIVE) ? substr($token->text, strlen('namespace\\')) : $token->text;
        [$first, $rest] = array_pad(explode('\\', $name, 2), 2, null);
        $import = $token->is(T_NAME_RELATIVE) ? null : ($imports[strtolower($first)] ?? null);

        return $import !== null
            ? $import.($rest === null ? '' : "\\{$rest}")
            : ltrim("{$namespace}\\{$name}", '\\');
    }

    /** @param  list<PhpToken>  $tokens */
    private static function useOf(array $tokens, int $index): string
    {
        $isName = fn (int $at): bool => ($tokens[$at + 1] ?? null)?->is(T_DOUBLE_COLON) === true
            && ($tokens[$at + 2] ?? null)?->is(T_STRING) === true
            && $tokens[$at + 2]->text === 'NAME';

        if (! $isName($index)) {
            return self::USED;
        }

        // Výčet v rameni `match` a v `case`: `A::NAME, B::NAME => …`.
        $after = $index + 3;
        while (($tokens[$after] ?? null)?->is(',') && ($tokens[$after + 1] ?? null)?->is(self::NAMES) && $isName($after + 1)) {
            $after += 4;
        }

        $before = $index - 1;
        while ($before >= 3 && $tokens[$before]->is(',') && $isName($before - 3)) {
            $before -= 4;
        }

        return ($tokens[$before] ?? null)?->is([...self::COMPARISONS, T_CASE]) || ($tokens[$after] ?? null)?->is([...self::COMPARISONS, T_DOUBLE_ARROW])
            || self::isSearched($tokens, $index)
            ? self::COMPARED
            : self::NAME;
    }

    /**
     * Stojí jméno přímo v argumentu `in_array` nebo `array_search` (i jako prvek pole v něm)?
     *
     * @param  list<PhpToken>  $tokens
     */
    private static function isSearched(array $tokens, int $index): bool
    {
        $closed = 0;

        for ($at = $index - 1; $at > 0 && ! $tokens[$at]->is([';', '{', '}']); $at--) {
            if ($tokens[$at]->is([')', ']'])) {
                $closed++;
            } elseif ($tokens[$at]->is(['(', '['])) {
                if ($closed > 0) {
                    $closed--;
                } elseif ($tokens[$at]->is('(')) {
                    return in_array(ltrim(strtolower($tokens[$at - 1]->text), '\\'), self::SEARCHES, true);
                }
            }
        }

        return false;
    }
}
