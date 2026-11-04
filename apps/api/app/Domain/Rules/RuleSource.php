<?php

namespace App\Domain\Rules;

/**
 * Odkud je dohoda, která platí ({@see RuleInEffect}): potvrzená dohoda řemeslníka, nebo výchozí
 * věta druhu, když žádná dohoda není („výchozí, bez dohody“, #259).
 */
enum RuleSource: string
{
    case Agreement = 'agreement';
    case Default = 'default';
}
