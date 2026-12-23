<?php

namespace App\Domain\Proposals\Types\Question;

/**
 * Obsah otázky, na kterou se odpovídá jen vybranou možností, ne vlastními slovy: na odpovědi stojí věc, kterou provede kód,
 * a slova, kterým nerozumí, by kartu zavřela bez rozhodnutí (#238). Kdo značku nemá, bere obojí. Větou v rozhovoru jde
 * odpovědět dál ({@see AnsweredBySentence}): Bára z ní vybere možnost.
 */
interface OptionsOnly {}
