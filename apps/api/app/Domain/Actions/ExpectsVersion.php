<?php

namespace App\Domain\Actions;

/**
 * Akce nese verzi agregátu, kterou volající viděl (`expectedVersion`, ADR 0038): zastaralý příkaz
 * skončí konfliktem ({@see Outcome::Conflict}). Jen u ní smí API vrátit 409
 * (`ActionFailure::from`); značku má právě akce s vlastností `expectedVersion` (hlídá test).
 */
interface ExpectsVersion extends Action {}
