# Remeslobot

Kořen monorepa pro relaunch (ADR 0001). Vize: `docs/vize/vize-v4.md`. Spuštění a testy: `README.md`.

## Pravidla repa

- Repo je čisté: žádné soubory ze šablon, které nepotřebujeme (ukázkové testy, licence šablon, `AGENTS.md`/`CLAUDE.md` generované nástroji, uvítací stránky).
- PHP běží jen v Dockeru, lokálně se neinstaluje. Testy pouštěj ve službě `test` bez `setup` (`docker compose run --rm test vendor/bin/pest …`, celá sada `docker compose run --rm test composer test` nebo `pnpm test:api`); `docker compose run --rm setup` jen jednou a po změně `composer.lock` (README, Rychlé testy v Dockeru).
- Každý ticket splní `docs/agents/definice-hotovo.md`.
- Jazyku rozumí model: žádné ručně psané parsery češtiny ani regexy či slovníky nad přirozeným jazykem; výjimkou jsou strukturované identifikátory (E.164, e-mail, IČO) (ADR 0041).
- Celá aplikace je online: žádná offline fronta ani outbox v mobilu (ADR 0043).
- S modelem se mluví jen přes port `App\Domain\Ai` v kanonickém formátu nezávislém na providerovi; tvar API providera jen v jeho překladači (ADR 0041). Výjimkou je soudce evalů, který běží mimo aplikaci (ADR 0045), a služba `voice` (`apps/gateway/src/voice`), která mluví s hlasovým modelem přímo za vlastním rozhraním mozku (`apps/gateway/src/voice/brain/`; rozsah výjimky v ADR 0041, oddíl „Telefon“).
- Žádné god soubory: soubor má jednu odpovědnost a kód se dělí modulárně a logicky podle odpovědností, ne na „Helpers2“. Délka je signál, ne cíl: nad 300 řádků produkčního kódu (test 500) se zamysli, jestli soubor pořád dělá jednu věc – když ano, nech ho být; CI na to jen upozorní (`scripts/check-file-length.ts`). PR shodí až soubor nad 600 řádků (test 1000); výjimky s důvodem patří do `scripts/file-length-exceptions.json`. Nikdy nevytvářej třídu jen kvůli délce (kód přesunutý doslova), nemaž prázdné řádky, neslévej řádky a nepřeformátovávej komentáře, aby se soubor vešel.
- Jednoduchost má přednost: před každou implementací i review si přečti `docs/agents/engineering-principles.md` (jak přemýšlet o návrhu; splnění kritérií ticketu samo nestačí). Před odevzdáním odpověz: kdybys na začátku znal vše, co víš teď po review, navrhl bys výsledné řešení stejně? Když ne, přehodnoť návrh před další opravou. Od třetího věcného kola review a při opakovaném nálezu v témže mechanismu se posuzuje celý výsledný rozdíl proti původnímu požadavku, ne jen přírůstek.
- Mimo PHP jen TypeScript, žádný `.js`, `.mjs`, `.cjs` ani `.jsx`; výjimkou je jen `docs/design/` (CI hlídá `scripts/check-typescript-only.ts`; nutné výjimky s důvodem a odkazem na dokumentaci patří do `scripts/typescript-only-exceptions.json`).
- Varianty téže věci (druhy vět, kanály, stavební kameny katalogu Hlídače: signály, podmínky, akce…) jsou moduly za jedním rozhraním v registru; jádro se podle druhu nevětví (žádný `if`/`match` nad druhem). Nový druh = nový modul a registrace.
- Každý modul i každá varianta má vlastní podsložku podle domény, ne všechno naplocho v jedné složce; víc malých podsložek s jednou odpovědností je v pořádku.
- Před novou funkcí hledej existující a znovupoužij ji; žádná duplicitní logika.
- Názvy v kódu jsou anglicky: soubory, třídy, metody, proměnné, tabulky, sloupce, klíče, události i gitové větve; doménové pojmy podle anglických názvů v `CONTEXT.md`. Česky smí být komentáře, popisy testů, texty pro uživatele a data. Staré české názvy přejmenuje #124.
- Expo a React Native se mění s každým SDK: před prací s jejich API si přečti dokumentaci verze z `apps/mobile/package.json` (https://docs.expo.dev/versions/), ne z paměti.

## Agent skills

### Issue tracker

Úkoly a specy jsou v GitHub Issues soukromého repa `tomaslachmann/remeslobot-app` (přes `gh`). See `docs/agents/issue-tracker.md`.

### Triage labels

Výchozích pět štítků: `needs-triage`, `needs-info`, `ready-for-agent`, `ready-for-human`, `wontfix`. See `docs/agents/triage-labels.md`.

### Domain docs

Jeden kontext: `CONTEXT.md` + `docs/adr/`. See `docs/agents/domain.md`.
