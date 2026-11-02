# Remeslobot

Kořen monorepa pro relaunch (ADR 0001). Vize: `docs/vize/vize-v4.md`. Spuštění a testy: `README.md`.

## Pravidla repa

- Repo je čisté: žádné soubory ze šablon, které nepotřebujeme (ukázkové testy, licence šablon, `AGENTS.md`/`CLAUDE.md` generované nástroji, uvítací stránky).
- PHP běží jen v Dockeru (`docker compose run --rm api …`), lokálně se neinstaluje.
- Každý ticket splní `docs/agents/definice-hotovo.md`.
- Jazyku rozumí model: žádné ručně psané parsery češtiny ani regexy či slovníky nad přirozeným jazykem; výjimkou jsou strukturované identifikátory (E.164, e-mail, IČO) (ADR 0041).
- Celá aplikace je online: žádná offline fronta ani outbox v mobilu (ADR 0043).
- S modelem se mluví jen přes port `App\Domain\Ai` v kanonickém formátu nezávislém na providerovi; tvar API providera jen v jeho překladači (ADR 0041).
- Expo a React Native se mění s každým SDK: před prací s jejich API si přečti dokumentaci verze z `apps/mobile/package.json` (https://docs.expo.dev/versions/), ne z paměti.

## Agent skills

### Issue tracker

Úkoly a specy jsou v GitHub Issues soukromého repa `tomaslachmann/remeslobot-app` (přes `gh`). See `docs/agents/issue-tracker.md`.

### Triage labels

Výchozích pět štítků: `needs-triage`, `needs-info`, `ready-for-agent`, `ready-for-human`, `wontfix`. See `docs/agents/triage-labels.md`.

### Domain docs

Jeden kontext: `CONTEXT.md` + `docs/adr/`. See `docs/agents/domain.md`.
