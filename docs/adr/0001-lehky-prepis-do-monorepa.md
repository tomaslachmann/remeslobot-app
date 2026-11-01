# Lehký přepis do monorepa s čistou databází

Původní Remeslobot (5 repozitářů, ~40 % mrtvého kódu, 4 generace AI asistenta, nefunkční testy, zranitelné PHP 8.4 na mod_php) se nedá dostat do „perfektního stavu“ úklidem. Stavíme ho znovu v jednom monorepu podle nového doménového modelu a ze starého kódu přebíráme jen ověřené kusy (generování ISDOC/QR, napojení na ARES, texty). Začínáme s čistou databází bez migrace dat, protože aplikace nikde neběží a starý datový model je přímo zdroj chyb.

## Considered Options

- Postupný úklid stávajícího kódu: zamítnuto, cíl je jiný doménový model i UX, ne jen méně kódu.
- Greenfield bez ohledu na starý kód: zamítnuto, zahodili bychom fungující a pracně odladěné integrace.
