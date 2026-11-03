<?php

namespace App\Domain\Actions\Ceiling;

/**
 * Výslovná značka akce, která se netýká jednoho zákazníka: nastavení a členové firmy, kroky
 * systému (fronta odchozích zpráv, soubory, vyřízení návrhů). Pod stropem verdiktu
 * ({@see VerdictCeiling}) pro ni platí jen povolení oblasti pro všechny zákazníky. Akce, která
 * zákazníka má, nese {@see ConcernsCustomer}; nástroj nad akcí s touto značkou, která se přesto
 * zákazníka týká, ji nejdřív přepne na {@see ConcernsCustomer}.
 */
interface ConcernsNoCustomer {}
