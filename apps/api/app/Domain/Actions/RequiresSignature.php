<?php

namespace App\Domain\Actions;

/**
 * Akce, která mění částku pro zákazníka nebo nejde vrátit. Bez platného podpisu
 * zařízení se neprovede (ADR 0033, research 04 §2b).
 */
interface RequiresSignature {}
