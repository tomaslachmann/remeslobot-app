<?php

namespace App\Domain\Drawer\Records;

/**
 * Značka druhu záznamu, který je jen pro aplikaci (pohled „Vše“ v přihrádce, #2066). Druh spojuje záznamy jiných druhů
 * a Bára je čte přímo u nich: kdyby ho viděla ve výčtu druhů, hledání ve všech druzích by vracelo doklady dvakrát.
 * {@see RecordKinds::all()} a {@see RecordKinds::names()} ho proto vynechají, {@see RecordKinds::find()} a čtení
 * aplikace ho znají.
 */
interface AppOnlyKind {}
