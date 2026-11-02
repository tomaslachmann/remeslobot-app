---
status: proposed
supersedes: 0019
---

# AI poskytovatelé v EU: pilot na Claude Haiku 5.5 přes Bedrock EU, přepis Deepgram EU; model se volí až po českém evalu

> Přepsáno 2. 11. 2026 podle rešerše `docs/fable/system-nad-agentem-reserse.md` (část 2 a 3) a rozhodnutí zakladatele K1, K2 a K8 v návrhu `docs/fable/system-nad-agentem.md` (§1.6, §11.1). Navržené, dokud o modelu nerozhodne eval #110 a o přepisu spike #109.

**Model pro pilot:** Claude Haiku 5.5 přes Amazon Bedrock s geografickým profilem `eu.anthropic.claude-haiku-5-5`, volaný ze zdroje `eu-central-1` (z Londýna nebo Curychu by profil zahrnul UK a CH). Všechny tahy parťáka běží s `effort: low` a vypnutým přemýšlením, finální průchod krystalizace s `effort: medium`. Sonnet 5.5 (`eu.anthropic.claude-sonnet-5-5`) dostanou čtyři úlohy: pravidlo z věty, ceník z fotky, zametač a karanténa mailů. Opus ne: přemýšlení nejde vypnout a stojí dvojnásobek Sonnetu. Anthropic API přímo se nepoužívá, EU rezidenci nemá.

**Volba modelu až po evalu (K1).** Do konce ledna 2027 proběhne český eval na 200 vstupech (#110) a měření latence z EU VM. Kandidáti: Haiku 5.5, GPT-6 Luna na Azure Data Zone EU (`swedencentral` nebo `germanywestcentral`), Mistral Small 4 na `api.eu.mistral.ai`, Gemini 3.8 Flash jako měřítko kvality. Do té doby se staví na Haiku 5.5. Model je konfigurace nad portem nezávislým na providerovi (ADR 0041); prompty jsou čistý text bez značkování providera a rozdíly se řeší evalem.

**Záložní provider až podle potřeby (K8).** Překladače Anthropic Messages a OpenAI Responses vznikají hned (#102), Chat Completions s evalem (#110). Produkční záloha (konfigurace, failover, nasazení) přijde, až ji eval nebo výpadek ukáže jako potřebnou; účet Azure s Data Zone EU se založí předem. Failover jde nejdřív v rámci platformy (Sonnet → Haiku), teprve pak na jinou platformu.

**Přepis řeči (K2):** jen na serveru (ADR 0042). Primárně Deepgram Nova-3 na `api.eu.deepgram.com` (čeština v realtime, keyterm prompting jmen a položek ceníku), záloha Soniox stt-rt-v5 EU. ElevenLabs Scribe v2 Realtime (jediný s publikovanou českou chybovostí, EU jen Enterprise) jen ve spiku #109 na testovacích datech. Rozhodne spike #109 na vlastních nahrávkách.

**Syntéza řeči pro telefon:** Azure TTS cs-CZ v EU, s navrženou změnou ADR 0034.

Pravidla: každý zpracovatel AI má DPA, zpracování v EU, nulovou retenci a opt-out z tréninku; obsah zákazníků jde do modelu jen podle ADR 0041.

## Considered Options

- GPT-6 Luna na Azure Data Zone EU jako primární: nejsilnější alternativa s publikovanou latencí, rozhodne eval; do té doby záloha.
- Mistral Small 4 jako primární (původní verze tohoto návrhu): nemá doložený strict JSON ani češtinu; zůstává levný kandidát v evalu.
- Voxtral pro přepis (navržený ADR 0019 a původní verze tohoto návrhu): Voxtral Transcribe 2 češtinu nemá a u verze 3 není seznam jazyků publikovaný.
- Gemini 3.8 Flash: nejlépe deklarovaná čeština, ale od 1. 1. 2027 násobně dražší; jen měřítko v evalu.
- Přepis v telefonu: zamítnuto (ADR 0042).

## Consequences

- Zpracovatelé AI v pilotu: AWS (Bedrock), Deepgram a s telefonem Microsoft (Azure TTS); s produkční zálohou přibude Microsoft (Azure OpenAI).
- Typická firma stojí ≈ 50 Kč LLM měsíčně (návrh §1.6); stropy a degradace jsou v navrženém ADR 0030.
- Dostupnost a kvóty Haiku 5.5 v EU profilu a cenu s regionální přirážkou ověřit v konzoli AWS před pilotem.
