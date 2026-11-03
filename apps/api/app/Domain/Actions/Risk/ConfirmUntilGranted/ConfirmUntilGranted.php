<?php

namespace App\Domain\Actions\Risk\ConfirmUntilGranted;

/**
 * Značka třídy rizika „na potvrzení, dokud řemeslník oblast nepovolí“
 * ({@see ConfirmUntilGrantedRisk}): akce s penězi nebo závazkem (doklad, potvrzení termínu
 * nebo platby, změna ceníku, mazání). Akci s podpisem zařízení (`RequiresSignature`) třída
 * patří i bez značky.
 */
interface ConfirmUntilGranted {}
