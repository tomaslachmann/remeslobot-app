<?php

namespace App\Domain\Proposals\Types\Question;

use App\Domain\Proposals\Allowances\CardAllowances;

/**
 * Obsah otázky, na kterou se Bára ptá i s dohodou o samostatnosti (srážka dvou zákazníků). „Příště se neptat“ by na ní
 * nic neušetřilo, proto ho karta nenabídne a nepřijme ({@see CardAllowances}, #488), ať by po odpovědi provedla cokoli.
 */
interface AskedDespiteAgreement {}
