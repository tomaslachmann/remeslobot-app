<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas;

use App\Domain\Rooms\Outbound\Acts\MessageActs;

/**
 * Oblast, do které patří zpráva, kterou parťák zákazníkovi zahajuje vlastními slovy ({@see TemplateAreas::ownTexts()}):
 * úkon takové zprávy ji nese i tam, kde typ zprávy není po ruce (fronta, schválení karty; {@see MessageActs}).
 * Dnes oblast zpráv.
 */
interface HoldsOwnTexts extends TemplateArea {}
