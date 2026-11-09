<?php

namespace App\Domain\Drawer\Sections;

use App\Support\Registry\Named;

/**
 * Přihrádka šuplíku (CONTEXT: Přihrádka; vize 5.7, návrh 33): jedna z devíti pevných částí
 * šuplíku. Každá je modul ve vlastní podsložce a jméno je její stálé jméno v kontraktu; název
 * pro řemeslníka má aplikace. Pořadí neurčuje přihrádka, ale registr ({@see Sections}).
 *
 * Obsah přihrádky sem zatím nepatří, čte ho ticket té přihrádky.
 */
interface Section extends Named {}
