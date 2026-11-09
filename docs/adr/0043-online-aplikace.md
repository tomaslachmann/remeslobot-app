---
status: accepted
---

# Aplikace je online: bez offline fronty, bez signálu jen čtení

Mobilní aplikace i všechny kanály běží online. V telefonu není fronta akcí ani lokální databáze jako outbox; zápis je vždy požadavek na server. Tahy parťáka, návrhy, diktát i odchozí zprávy žijí na serveru, takže výpadek signálu u řemeslníka nic neztratí, jen odloží jeho rozhodnutí.

- **Bez signálu** aplikace ukáže poslední načtená data (rozhovor dne, návrhy, šuplík) z cache dotazů, jen ke čtení, a lišta řekne „nejsi online“. Tlačítka návrhů a mikrofon jsou neaktivní („diktát potřebuje signál“). Po návratu signálu se spojení obnoví a stav načte znovu; nic se nepřehrává, kromě rozběhnutého zápisu (upřesnění níže).
- **Zůstává idempotence a souběh:** každý požadavek nese idempotenční klíč (UUIDv7 z telefonu), aby opakování po výpadku uprostřed požadavku akci neprovedlo dvakrát; agregáty nesou `version` a konflikt dvou zařízení vrátí „zastaralé“ (ADR 0038).
- **Výjimka: odpověď z oznámení bez signálu.** Nativní handler akce v oznámení zkusí požadavek odeslat nejvýš třikrát do 30 s se stejným idempotenčním klíčem; když neuspěje, ukáže oznámení „nepodařilo se odeslat, otevři Báru“. Návrh zůstává na serveru nevyřízený. Jinak v mobilu nic nečeká, kromě rozběhnutého zápisu přerušeného výpadkem (upřesnění níže).
- **Diktát** drží WebSocket přes gateway (ADR 0042). Při výpadku uprostřed se nahrávání ukončí, telefon ukáže, co se stihlo, a po připojení nabídne pokračovat novým diktátem s předchozím blokem. Audio se v mobilu neuchovává.
- **Kanály zákazníků na signálu řemeslníka nezávisí:** hovory, výloha i mail obsluhuje parťák na serveru dál a oznámení počká.

## Considered Options

- Offline fronta zápisů v nativní aplikaci se SQLite (navržený ADR 0025, předtím 0020 v PWA): zamítnuto, druhá cesta každého zápisu s vlastními testy a konflikty; s agentem na serveru a návrhy, které žijí na serveru, fronta v mobilu nepřidává nic, co by řemeslník bez signálu potřeboval.
- Rozpoznávání řeči v telefonu jako diktát bez signálu: zamítnuto (ADR 0042).

## Consequences

- Nahrazuje navržený ADR 0025 (a s ním 0020). Upřesňuje ADR 0038: identita UUIDv7 z telefonu slouží idempotenci požadavku, ne frontě, a „zastaralé“ platí pro dvě zařízení.
- Definice hotovo místo „funguje bez signálu“ chce online chování podle tohoto ADR.
- Mobilní tickety nestaví outbox ani replay (kromě krátkého opakování rozběhnutého zápisu v paměti, upřesnění níže); testují stav „nejsi online“, opakování odpovědi z oznámení a tohoto zápisu.

Upřesnění z implementace (#170):
- Idempotenční klíč požadavku nese hlavička `Idempotency-Key` s UUIDv7 (rozhodnutí manažera k #32). Na serveru ho ověří sdílené middleware `idempotent` (`RequireIdempotencyKey`) u každého zápisového endpointu volaného z mobilu (#414; výjimky se zdůvodněním, třeba přihlášení nebo zpráva rozhovoru s ID záznamu z telefonu, hlídá architektonický test `tests/Arch/IdempotentWritesTest.php`), a kontroler ho předá `Actions::run`; idempotence sama zůstává jen tam (ADR 0035). Bez platného klíče je požadavek 422, klíč jiného příkazu (jiné tělo nebo jiný endpoint) je u takového požadavku odmítnutí `idempotency_key_reused`; kolize klíče, který odvodil server, zůstává chybou 500. Kontrakt hlavičku u takových endpointů uvádí jako povinnou.

Upřesnění z implementace (#112):
- Zápis, který už běžel a přerušil ho výpadek (síťová chyba nebo časový strop), klient API sám zopakuje se stejným klíčem: nejvýš třikrát, poslední pokus smí začít nejpozději 60 s po odeslání. Čeká jen rozběhnutý požadavek v paměti, nic se neukládá a po restartu nepokračuje. Co začalo bez signálu, se neopakuje. Platí jen pro cesty, kde klíč drží server (`params.header` podle kontraktu a zpráva rozhovoru s ID záznamu); přihlášení, kód SMS a odhlášení se samy neopakují.
