<?php

namespace App\Domain\Rules\Kinds;

use App\Domain\Rules\Internal\RuleDraft;

/**
 * Druh, jehož kanonickou větu skládá kód z parametrů (ADR 0032, review #1298 S1): řemeslník pak nemůže potvrdit
 * jinou větu, než podle jakých parametrů dohoda poběží. Zápis ({@see RuleDraft}) použije tuhle větu místo věty
 * volajícího na každé cestě; výchozí věta druhu ({@see RuleKind::fallback()}) se skládá stejnou cestou.
 */
interface ComposesSentence extends RuleKind
{
    /**
     * Kanonická věta z parametrů v uloženém tvaru ({@see RuleKind::params()}).
     *
     * @param  array<string, mixed>  $params
     */
    public function sentence(array $params): string;
}
