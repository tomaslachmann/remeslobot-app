---
status: proposed
---

# Každé volání AI má záznam a cenu, firma má rozpočet v Kč, a změna promptu nebo modelu vyžaduje zelenou eval sadu

Tabulka `ai_calls (company_id, card_id, kind: stt|llm|vision, provider, model, input_tokens, cached_tokens, output_tokens, audio_seconds, cost_microusd, t_upload_ms, t_stt_ms, t_llm_ms, t_total_ms, status)` je účetnictví AI. Cena se počítá z ceníku v configu při zápisu, ne zpětně. Firma má měsíční rozpočet **60 Kč** (měkký limit 40 Kč: upozornění v aplikaci; tvrdý: nové záznamy se řadí do fronty do dalšího měsíce, Hlídač bez textu běží dál, formuláře fungují). Rozpočet se vynucuje před voláním (Redis počítadlo + DB), ne jen zobrazuje (chyba starého systému z auditu). Na záznam: audio max 3 min, `max_tokens` 2 000, max 3 čtecí nástroje, 1 eskalace na dražší model, 2 pokusy při nevalidním JSON. Globálně: denní útrata > 3× průměr posledních 7 dní → alarm a vypnutí eskalace; > 10× → vypnutí AI vstupů s hláškou. Trial má poloviční limity, firma v režimu jen pro čtení má AI vypnutou. Limit se uživateli nezveřejňuje jako produktové číslo; v nastavení vidí „AI tento měsíc: 4 Kč“.

**Eval sada** je test v CI: `apps/api/tests/Ai/cases/*.yaml` se 120 případy (přepisy jako text, fotky, přeposlané zprávy včetně injekcí, opravy), každý s fixture kontextu, očekávanou kartou a tolerancemi. Skórování je deterministické v PHP. Prahy: částky a jednotky ≥ 97 %, karet bez chyby ≥ 85 %, porušení pravidel (akce mimo allowlist, data z injekce mimo `request_summary`) = 0, zbytečné otázky ≤ 10 %; pokles > 2 body proti `main` = červená. Běží na PR, který mění `app/Ai/**`, prompty, DTO s `#[AiTool]` nebo model v configu, a nightly na `main` proti primárnímu i záložnímu modelu; běžný CI job používá fake providery (`Agent::fake()`, `Transcription::fake()`, `preventStrayPrompts()`) a žádnou síť. Prompt a schema mají verzi (`prompt_version` na kartě), prompty jsou soubory v repu. Audio sada (30 nahrávek z terénu) běží ručně a při změně STT. Test ticha Hlídače (ADR 0027) běží vždy.

Produkční smyčka: diff návrh/potvrzení z `card_revisions` a `card_decisions` se týdně prochází, 20 největších rozdílů se anonymizuje (generátor jmen, částky zachovány) a po ručním schválení v PR přidá do sady. Severní metrika: podíl karet potvrzených bez úpravy a čas instalace → první odeslaná nabídka/faktura.

## Considered Options

- Limit v minutách diktátu (O7): zamítnuto, minuty jsou menšina spotřeby a zvou ke kreditovému myšlení ze staré verze.
- Trojice limitů (minuty, tahy, zprávy; návrh C): zamítnuto, jeden rozpočet v Kč pokryje změny poměru STT/LLM i budoucí kanály.
- LLM jako soudce v evalu: v MVP ne, pole karty jdou porovnat deterministicky; zvážit po MVP jen pro texty zpráv.
- Log jen v Sentry/stdout: zamítnuto, není dotazovatelný per firma a není v GDPR exportu.

## Consequences

- `ai_calls` je součást exportu dat firmy; retence 12 měsíců.
- Náklad eval běhu ≈ 0,1 $ (Haiku 5.5 / Small 4) na běh; nightly rozpočet v CI secrets.
- Review skill odmítne PR, který mění prompt nebo schema bez zeleného `ai-eval`.
