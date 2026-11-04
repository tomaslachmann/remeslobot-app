<?php

namespace App\Domain\Actions\Ceiling;

/**
 * Výslovná značka akce, která se netýká jednoho zákazníka: nastavení a členové firmy, kalendář,
 * odpověď řemeslníka na návrh a kroky systému nad obsahem souboru (objekt sdílený vazbami
 * k různým subjektům: výsledek antivirové kontroly, obnova, výmaz objektu), které parťák
 * nespouští. Pod stropem verdiktu ({@see VerdictCeiling}) pro ni platí jen povolení oblasti pro
 * všechny zákazníky. Akce nad agregátem se zákazníkem (soubor se subjektem, příloha zprávy,
 * zpráva ve frontě odchozích, krok nad návrhem) nese {@see ConcernsCustomer}, i když ji dnes
 * spouští jen systém (review #348, kolo 2, S1); nástroj nad akcí s touto značkou, která se přesto
 * zákazníka týká, ji nejdřív přepne na {@see ConcernsCustomer}.
 */
interface ConcernsNoCustomer {}
