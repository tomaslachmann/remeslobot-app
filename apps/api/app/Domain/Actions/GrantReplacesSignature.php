<?php

namespace App\Domain\Actions;

/**
 * Akce s podpisem zařízení, u které podepsané povolení oblasti nahradí podpis, když ji provádí
 * parťák za uživatele (zakladatel 5. 11. 2026, #275). Rozhoduje o tom příkaz svou deklarací: akce
 * bez této značky bez podpisu neprojde ani po povolení. Sleva a dobropis ji nikdy nenesou
 * a patří do `AlwaysConfirm`.
 */
interface GrantReplacesSignature extends RequiresSignature {}
