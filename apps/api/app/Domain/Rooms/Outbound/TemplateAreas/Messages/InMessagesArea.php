<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas\Messages;

/**
 * Značka typu v oblasti zpráv ({@see MessagesArea}): povolení oblasti platí pro typ jen s ní (#1613). Nese ji jen
 * vlastní text, který Bára zákazníkovi zahajuje sama (`write_customer`, #2023; zakladatel 5. 12. 2026: „ber to tak, ze
 * kazda akce je i autoriazce dohoda. tzn muze to uziovatel zakazat“). Šablony zpráv ji nenesou a chodí dál kartou.
 */
interface InMessagesArea {}
