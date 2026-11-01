# Remeslobot

Kořen monorepa pro relaunch (ADR 0001). Vize: `docs/vize/vize-v4.md`. Spuštění a testy: `README.md`.

## Pravidla repa

- Repo je čisté: žádné soubory ze šablon, které nepotřebujeme (ukázkové testy, licence šablon, `AGENTS.md`/`CLAUDE.md` generované nástroji, uvítací stránky).
- PHP běží jen v Dockeru (`docker compose run --rm api …`), lokálně se neinstaluje.
- Každý ticket splní `docs/agents/definice-hotovo.md`.
- Expo a React Native se mění s každým SDK: před prací s jejich API si přečti dokumentaci verze z `apps/mobile/package.json` (https://docs.expo.dev/versions/), ne z paměti.

## Agent skills

### Issue tracker

Úkoly a specy jsou v GitHub Issues soukromého repa `tomaslachmann/remeslobot-app` (přes `gh`). See `docs/agents/issue-tracker.md`.

### Triage labels

Výchozích pět štítků: `needs-triage`, `needs-info`, `ready-for-agent`, `ready-for-human`, `wontfix`. See `docs/agents/triage-labels.md`.

### Domain docs

Jeden kontext: `CONTEXT.md` + `docs/adr/`. See `docs/agents/domain.md`.
