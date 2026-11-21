<?php

use App\Domain\Assistant\Gate\GateSteps;

/*
 * Pořadí kroků brány (#345): je to jen pořadí registrace v tagu, proto ho test připíná
 * (review #375 L2). Každé místo má důvod:
 * - `mode_allowlist` první: nástroj mimo režim dostane „tu ho nemáš“, nic nenačte a model
 *   se nedozví jeho schéma (review #373 L3);
 * - `turn_source` hned po něm (#731): zdroj tahu (navazující tah) zápisové nástroje odmítne dřív, než se čte jejich vstup;
 * - `card_cap` hned za zdrojem (#248): na plném denním stropu karet Hlídače otázku řemeslníkovi odmítne dřív, než se čte
 *   její vstup, ať model neopravuje vstup otázky, kterou stejně nepoloží;
 * - `tool_input` před rozsahem: rozsah čte zákazníka z argumentů volání, které už musí odpovídat
 *   schématu (review #373 L4);
 * - `charset` hned za vstupem (#1209): písmena mimo latinku hledá ve vstupu, který už odpovídá schématu, a před rozsahem a rizikem,
 *   ať text s jiným písmem nic nenačte ani nenavrhne;
 * - `customer_scope` před třídou rizika: povolení oblasti se hledá jen v rozsahu zákazníka tahu,
 *   o cizím zákazníkovi se brána na povolení vůbec neptá (#344);
 * - `risk_class` před tvrzeními: rozhoduje o volání, které ostatní kroky pustily;
 * - `claims` po nich (#625): scénář se čte a tvrzení se ptají na povolení oblasti jen u odpovědi,
 *   kterou brána už pustila v režimu, se vstupem podle schématu a v rozsahu zákazníka tahu;
 * - `silent_customer` poslední (#1071): „mluvím jen já“ odpověď jen pošle na kartu, nic neodmítá, takže na pořadí
 *   proti kroku tvrzení nezáleží (platí přísnější) a odpověď, kterou dřívější krok odmítl, se na něj neptá.
 */

it('kroky brány se ptají v pořadí allowlist režimu, zdroj tahu, strop karet, vstup, znaková sada, rozsah zákazníka, třída rizika, tvrzení, mluvím jen já', function () {
    expect(app(GateSteps::class)->names())->toBe(['mode_allowlist', 'turn_source', 'card_cap', 'tool_input', 'charset', 'customer_scope', 'risk_class', 'claims', 'silent_customer']);
});
