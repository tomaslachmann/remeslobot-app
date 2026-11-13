# Experiment: kontrola streamu před TTS nebo oprava během řeči

Pouze PoC `mode=brain`, externí TTS (vertex/gemini/azure). Výchozí chování beze změny.

Do existujícího `/answer?mode=brain&tts=vertex&prompt=tts2&gsplit=first&history=text&greet=model&tools=customer` přidej:

- `&check=sentence`: věta čeká na schválení; zamítnutí zastaví zbytek odpovědi.
- `&check=repair`: text jde do TTS hned. Kontrola běží souběžně po větách, při nálezu zruší syntézu, vyprázdní audio a zruší generování. Po potvrzení zrušení požádá Realtime o konkrétní přirozenou opravu. Nejvýš jedna oprava mezi promluvami zákazníka. Zákazník má přednost a zruší čekající opravu i kontroly.

Nezávislý kontrolní model: `VOICE_CHECK_MODEL` (výchozí model z `settings.responsesBackend`). Používá existující čtečku OpenAI klíče a region hovoru. Timeout 8 s, žádný fallback na schválení. Selhání kontroly zastaví výstup; nevyrábí nález ani omluvu.

Textový placený smoke test bez telefonu, mikrofonu a TTS:

```sh
node --no-warnings tools/check-sentences.ts
```

Offline testy a typy:

```sh
npm test
npm run typecheck
```

Log `sentence_check`: věta, verdikt, důvod, `check_ms` a `wait_ms` (fronta + kontrola). `correction_stop`: zahozené ms zvuku. `correction_requested`: oprava předaná Realtime. Kombinuj s existujícími `bara_segment` pro poslech a časování. Přesná hranice slov, která zákazník slyšel, není dostupná: celý generovaný přepis není přepis skutečně přehrané řeči. Nález může přijít až po vyslovení celé věty.

Jde o nový experimentální judge, nikoli adaptér produkčního Laravel ClaimCheck. Nástroje zůstávají mockované. Judge dostává instrukce, profil, přepisy a výsledky nástrojů; předchozí schválené věty stejné odpovědi. Jde o modelovou kontrolu bez záruky zachycení; dělení vět je konzervativní (data/zkratky mohou prodloužit buffer). Pozdější věta může změnit význam dříve schválené věty. Nemění se brána zápisů, nástroje ani produkční aplikace.

Ověřeno lokálně: 17 offline testů a TypeScript. Živý smoke test v tomto prostředí nedoběhl k verdiktu; kvalita judge, reálná latence a přirozenost hlasové opravy zatím nezměřeny. Telefon se netestoval. Server nebyl restartován.

## Živý textový smoke test 13. 11.

Po přidání EnvHttpProxyAgent pro Node 24.1 a diagnostickém timeoutu `VOICE_CHECK_TIMEOUT_MS=30000` prošly 4/4 případy: pozdrav 7498 ms, nepodložená cena zamítnuta 1587 ms, nepodložená rezervace zamítnuta 1957 ms, otázka na adresu 1458 ms. Jde o jednotlivé vzorky včetně sítě/proxy, ne benchmark ani hlasový test. Původní timeout 8 s byl příliš těsný pro některé studené požadavky. Výchozí timeout zůstává 8 s.

Aktuální server spuštěn na http://127.0.0.1:18789, `/health` vrací `ok`. Starý proces na 8789 nebylo dovoleno ukončit; 8790 byl obsazený. Telefonní směrování nebylo změněno.
