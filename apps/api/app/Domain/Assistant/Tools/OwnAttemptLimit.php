<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Assistant\Internal\ToolCalls;

/**
 * Nástroj, který si neúspěšná volání v tahu hlídá vlastním počítadlem pokusů (šev odchozího textu `OutgoingText`, rozhodnutí myslícího tahu `AnswerAttempts`) a s posledním
 * pokusem řekne Báře, co dál. Brána u něj nehlídá opakování stejného volání ({@see ToolCalls}, #1275): přesnější strop
 * nástroje a jeho věta mají přednost před obecnou větou o opakování. Nástroj se stropem nižším než
 * `RepeatedCallGuard::SAME_RESULTS + 1` (dnes `revisit_at` se stropem 2) značku nepotřebuje: skončí tah dřív, než brána
 * uvidí třetí stejné volání. Nástroj na odpověď režimu to rozhraní nepotřebuje,
 * ten se nehlídá vždy.
 */
interface OwnAttemptLimit extends TurnTool {}
