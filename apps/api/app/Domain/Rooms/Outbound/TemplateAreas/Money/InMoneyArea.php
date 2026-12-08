<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas\Money;

/**
 * Značka typu akce v oblasti peněz ({@see MoneyArea}): povolení oblasti peněz platí pro akci jen s ní (#1613).
 * Nese ji vystavení dokladu a zápis ruční platby (zakladatel 3. 11. 2026: peníze, tedy doklad, storno a potvrzení
 * platby, jsou na povolení jako ostatní oblasti). Akce s podpisem zařízení povolení z dohody stejně nedostane, dokud
 * dohoda není podepsaná (`AutonomyRules`).
 */
interface InMoneyArea {}
