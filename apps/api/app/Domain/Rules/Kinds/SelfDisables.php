<?php

namespace App\Domain\Rules\Kinds;

use App\Domain\Rules\Actions\DisableRule;

/**
 * Druh, jehož dohoda se sama vypne, když řemeslník třikrát za sebou zahodí krok podle ní ({@see DisableRule}, #1219).
 * ADR 0044 doslova: samovypnutí „platí jen pro volné věty“ (zakladatel 4. 11. 2026: „Jen volné věty (Doporučeno)“).
 * Druh bez této značky (vynucené druhy, tón) se sám nevypne nikdy; jádro se podle jména druhu nevětví.
 */
interface SelfDisables extends RuleKind {}
