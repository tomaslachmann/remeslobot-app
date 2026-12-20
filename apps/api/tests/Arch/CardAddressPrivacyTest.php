<?php

/*
 * Adresa příjemce na kartě (#788, `withdrawal.address`) je jen pro řemeslníka: karta je návrh firmy a čte ji jen
 * přihlášený člen přes API firmy. Místnost zákazníka (výloha a ostatní kanály) a portál s návrhy nic společného
 * nemají, takže adresa se tam nemá jak dostat.
 */
test('portál zákazníka ani kanály zpráv nesahají na návrhy (karty řemeslníka)', function () {
    expect('App\Domain\CustomerPortal')->not->toUse('App\Domain\Proposals')
        ->and('App\Domain\Rooms\Channels')->not->toUse('App\Domain\Proposals');
});
