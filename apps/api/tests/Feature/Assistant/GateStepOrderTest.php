<?php

use App\Domain\Assistant\Gate\GateSteps;

/*
 * Pořadí kroků brány (#345): je to jen pořadí registrace v tagu, proto ho test připíná
 * (review #375 L2). Každé místo má důvod:
 * - `mode_allowlist` první: nástroj mimo režim dostane „tu ho nemáš“, nic nenačte a model
 *   se nedozví jeho schéma (review #373 L3);
 * - `tool_input` před rozsahem: rozsah čte zákazníka z argumentů volání, které už musí odpovídat
 *   schématu (review #373 L4);
 * - `customer_scope` před třídou rizika: povolení oblasti se hledá jen v rozsahu zákazníka tahu,
 *   o cizím zákazníkovi se brána na povolení vůbec neptá (#344);
 * - `risk_class` poslední: rozhoduje o volání, které ostatní kroky pustily.
 */

it('kroky brány se ptají v pořadí allowlist režimu, vstup, rozsah zákazníka, třída rizika', function () {
    expect(app(GateSteps::class)->names())->toBe(['mode_allowlist', 'tool_input', 'customer_scope', 'risk_class']);
});
