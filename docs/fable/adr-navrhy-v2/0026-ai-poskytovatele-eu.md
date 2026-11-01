---
status: proposed
supersedes: 0019
---

# AI poskytovatelé v EU: Voxtral na EU endpointu + Deepgram EU pro přepis, Claude Haiku 5.5 přes Bedrock EU + Mistral Small 4 EU pro karty; volba je konfigurace a rozhoduje eval

**Přepis řeči:** primárně Mistral `voxtral-mini-transcribe-3-0` (0,0035 $/min) na regionálním endpointu `api.eu.mistral.ai` (EU není výchozí endpoint; regionální endpointy nemají Batch ani Files API, což nepotřebujeme). Záloha **Deepgram Nova-3** (`cs`, EU endpoint, 0,0052 $/min dávkově). Čeština u Voxtral 3 je doložená v oznámení (CS v benchmarku FLEURS 45 pro dávkový i FLEURS 35 pro realtime přepis, „24 official EU languages“); kvalita na číslech a jednotkách není a rozhodne ji spike S1 (30 nahrávek z terénu, práh chybovost čísel < 5 %).

**Karty, opravy, texty a vision:** primárně **Claude Haiku 5.5** přes Amazon Bedrock s geografickým profilem `eu.anthropic.claude-haiku-5-5` voláným z `eu-central-1` (model card AWS: cílové regiony jen Frankfurt, Stockholm, Milán, Španělsko, Irsko, Paříž; structured outputs, explicitní cache od 512 tokenů, obrazový vstup). Cena podle Anthropic 0,10 $/0,50 $ za 1M tokenů (cache 0,01 $) plus 10 % regionální příplatek; ceník AWS v EU není ověřený. Záloha a varianta pro „jen EU společnost“: **Mistral Small 4** (0,15 $/0,60 $, cache 0,015 $) na EU endpointu. Eskalace složitých karet (víc než 6 řádků, víc akcí s křížovými referencemi, nízká jistota) na Sonnet 5.5 přes Bedrock EU, nejvýš jednou na kartu. Anthropic first-party API se nepoužívá: `inference_geo` zná jen `global` a `us`.

Volba je konfigurace v `laravel/ai` 1.3 (providery Bedrock, Mistral, Deepgram přes OpenAI-kompatibilní adaptér nebo vlastní driver) s failoverem jen při rate limitu, přetížení nebo chybějícím kreditu. Prompty jsou provider-neutrální, eval sada běží nightly proti primárnímu i záložnímu modelu. Pořadí primárního LLM potvrdí spike S2: pokud Mistral Small 4 dosáhne stejných prahů (částky a jednotky ≥ 97 %, karty bez chyby ≥ 85 %, 0 porušení) a Haiku není lepší o ≥ 3 body, zvolí se Mistral kvůli jedinému zpracovateli pro přepis i karty.

Pravidla: audio se po přepisu maže (24 h pro „přehrát úsek“ u nepotvrzené karty); kontext firmy jde do promptu bez kontaktů zákazníků; model má čtecí nástroje (`customers.search`, `catalog.suggest_items`, `jobs.find`) s `Actor::ai` a limitem 3 kroků; ZDR a opt-out z tréninku u obou poskytovatelů; přepínač `eu_only` per firma (jen Mistral); seznam zpracovatelů v podmínkách a v aplikaci.

## Considered Options

- ElevenLabs Scribe v2 jako záloha (ADR 0019): čeština výborně dokumentovaná, ale EU rezidence jen Enterprise; použije se jen jako reference kvality ve spiku na syntetických nahrávkách.
- Mistral Medium 3.5 jako primární LLM (T3): 10× dražší za stejnou kartu; kandidát jen pro vision, pokud Small 4 obraz neumí.
- OpenAI s EU rezidencí: jen po schválení a dodatku, +10 %; třetí kandidát.
- Gemini přes Vertex `eu`: třetí zpracovatel bez přínosu.
- Realtime přepis (Voxtral realtime 0,008 $/min, WebSocket): dvojnásobná cena, proces mimo FPM; jen pokud S1 ukáže dávkový přepis p50 > 3 s.

## Consequences

- Dva zpracovatelé AI (Mistral, AWS); AWS už je zpracovatel kvůli SES. Deepgram jen jako záloha s DPA (neověřeno).
- Náklady na firmu 3–30 Kč měsíčně podle intenzity; strop 60 Kč (ADR 0030).
- Dostupnost Haiku 5.5 v profilu označeném AWS jako „limited model selection“ a kvóty per region ověřit na účtu v S2 a požádat o navýšení předem.
