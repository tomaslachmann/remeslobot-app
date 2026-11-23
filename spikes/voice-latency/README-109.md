# Spike #109: měřicí skládačka pro přepis diktátu

Kód spiku, ne produkční kód. Plán a kritéria: `docs/research/dictation-stt-spike.md`, skripty k nahrání: `docs/research/dictation-stt-scripts.md`.
Vše běží z této složky (`spikes/voice-latency`) pod Node ≥ 24 bez build kroku. Žádná nová závislost: používá se `ws` a SDK Azure ze spiku #18.

## Co je nové proti spiku #18

| Soubor | K čemu |
|---|---|
| `tools/dictation-run.ts` | přehraje nahrávku v reálném čase po 20 ms přímo do přepisu z registru (bez serveru hovoru), zapíše deník JSONL |
| `report/dictation-score.ts` | z deníků a skriptů spočítá WER, entity, latence M3 a M4, stabilitu M5, rozdíl s keyterms a vážené skóre |
| `src/stt/soniox/`, `src/stt/speechmatics/` | adaptéry `soniox` (stt-rt-v6) a `speechmatics` (Enhanced) za rozhraním `transcriber.ts` |
| `src/stt/fake/` | falešný přepis `fake` pro zkoušku nasucho |
| `src/dictation/` | načtení skriptů, název nahrávky, normalizace a zarovnání (jen pro měření) |
| `tools/dictation-dryrun.ts`, `tools/dictation-adapter-check.ts` | zkoušky bez sítě a bez klíčů |

Změny v kódu #18 jsou jen přidávací: `maxSegmentMs` ve VAD OpenAI (výchozí vypnuto), jeden volitelný údaj v `TranscriberOptions`,
dva názvy klíčů a přednost proměnné prostředí v `config/env.ts`, tři řádky v `stt/registry.ts`.

## Nahrávky

1. Nahrát podle návodu v `docs/research/dictation-stt-scripts.md`, 20 nahrávek.
2. Název: `NN-prostredi-zarizeni-mluvci-pokus.wav`, například `02-hluk-iphone-m1-p1.wav`
   a `02-hluk-notebook-m1-p1.wav`. Prostředí je `ticho`, `hluk`, `auto` nebo `ozvena`, zařízení `iphone` nebo `notebook`, mluvčí `m1`,
   pokus `p1` (po opakování `p2`, skórovač vezme nejvyšší pokus).
3. Převod na 16 kHz mono (doporučeno, přehrávač to umí i bez toho, ale `ffmpeg` filtruje lépe):
   `ffmpeg -i vstup.wav -ar 16000 -ac 1 -c:a pcm_s16le 02-hluk-iphone-m1-p1.wav` do složky mimo repo, např. `~/dictation-rec/`.
   Přijímá se i `.raw` (PCM16 16 kHz mono) se stejným názvem.
4. Nahrávky ani deníky nepatří do gitu (`data/` je gitignorované; `--out` ukazuje kamkoli).
5. Přeřeknutí: do reference se promítnou ručně. Vytvořit `NN.reference.txt` (celý text, jak bylo skutečně řečeno) ve složce a předat
   skórovači `--reference-dir`. Bez souboru je reference text skriptu.

## Keyterms

Při `--keyterms` se seznam bere ze skriptu podle čísla nahrávky (řádek `**Keyterms:**`). Chce-li se jiný seznam, vedle nahrávky je
malý JSON `NN-prostredi-zarizeni-mluvci-pokus.keyterms.json` (nebo `--keyterms-file cesta.json`), který skript přebije:

```json
{ "keyterms": ["Horáková", "sifon", "bojler 80 l"] }
```

Pořadí = důležitost (nad limit provideru se ořízne od konce). Pevné `settings.hints` se nepoužívají. Bez `--keyterms` se providerovi nepošle nic.
Soubor skriptů se hledá v tomto checkoutu, ve worktree `.worktrees/…` jinak v hlavním checkoutu (kde mohou být necommitnuté); jinak `--scripts cesta.md`.

## Proměnné prostředí (jen názvy)

| Název | Pro koho | Poznámka |
|---|---|---|
| `SONIOX_API_KEY` | `soniox` | klíč z konzole; pro EU klíč z EU projektu |
| `SONIOX_REGION` | `soniox` | `eu` = `stt-rt.eu.soniox.com` (přístup se žádá v konzoli, Security & compliance); jinak globální endpoint |
| `SPEECHMATICS_API_KEY` | `speechmatics` | |
| `SPEECHMATICS_REGION` | `speechmatics` | `eu` (výchozí, `eu.rt.speechmatics.com`) nebo `global` |
| `SPEECHMATICS_MODEL`, `SPEECHMATICS_MAX_DELAY` | `speechmatics` | volitelné: výchozí `enhanced` a 1 s (0,7–4) |
| `OPENAI_API_KEY` | `openai`, `openai-live` | globální endpoint, fiktivní data |
| `AZURE_MAI_SPEECH_KEY`, `AZURE_MAI_SPEECH_REGION` | `mai` | resource ve Sweden Central jako v PoC |
| `VOICE_ENV_FILE`, `VOICE_DATA_DIR` | volitelně | `.env` s klíči (výchozí jako ve spiku #18); složka dat |

Klíče se čtou za běhu a nikam se nevypisují. Proměnná prostředí má přednost před souborem `.env`.

## Příkaz na kandidáta

```bash
cd spikes/voice-latency
# jeden kandidát, jedna nahrávka (v reálném čase, 2 min nahrávky = ~2 min běhu + 5 s doběh)
node --no-warnings tools/dictation-run.ts ~/dictation-rec/01-ticho-iphone-m1-p1.wav --candidate soniox --keyterms
node --no-warnings tools/dictation-run.ts ~/dictation-rec/01-ticho-iphone-m1-p1.wav --candidate soniox          # bez keyterms
# všech 20 nahrávek s keyterms (kandidáty pouštět postupně, ať jsou čisté latence)
for f in ~/dictation-rec/*-iphone-*.wav; do node --no-warnings tools/dictation-run.ts "$f" --candidate soniox --keyterms; done
```

Kandidáti: `openai` (gpt-transcribe), `openai-live` (gpt-live-transcribe), `mai`, `soniox`, `speechmatics`.
Volby: `--endpointing 700` (ms ticha na konec promluvy, stejné pro všechny; u Soniox je to `max_endpoint_delay_ms` v rozmezí 500–3000,
u Speechmatics `end_of_utterance_silence_trigger`, u MAI `Speech_SegmentationSilenceTimeoutMs`, u OpenAI náš VAD), `--max-segment 10000`
(pojistka OpenAI: po 10 s souvislé řeči vynucený commit, `0` = vypnuto; ostatní kandidáti ji ignorují), `--out soubor.jsonl`.
Deník (`data/dictation/*.jsonl`) obsahuje každý partial a final s časem příjmu `at`, `start_ms`, `end_ms`, každou sekundu hodinový záznam `sent`
(čas v audiu ↔ čas odeslání) a poznámky providera. Na `openai`, `openai-live` a `mai` platí stejné volby jako u ostatních.

## Příkaz na vyhodnocení

```bash
node --no-warnings report/dictation-score.ts data/dictation --out vysledky.md          # zařízení iphone, výchozí
node --no-warnings report/dictation-score.ts data/dictation --device notebook --reference-dir ~/dictation-rec/ref
```

Výstup (Markdown): metriky po kandidátech, prostředích a zařízeních; rozdíl s keyterms a bez nich; vážené skóre podle vah z oddílu 3.2
s vyřazovacími podmínkami (M4 p90 nad 2,5 s, čísla v tichu pod 90 %, preview model, final bez časů). Skóre se počítá z běhů s keyterms
a ze zařízení z `--device`. Co se neskóruje: M7 (pauzy) a M8 (halucinace) jen jako počet segmentů, nejdelší segment a počet „ehm“;
EU bez smlouvy se posuzuje ručně. Výsledky patří do `docs/research/dictation-stt-results.md`, surová data mimo repo.

## Zkouška bez klíčů

```bash
node --no-warnings tools/dictation-dryrun.ts       # ~20 s: vygeneruje WAV, pustí `fake` v tichu i v hluku s keyterms a bez, pak skórovač
node --no-warnings tools/dictation-adapter-check.ts  # Soniox a Speechmatics proti lokálnímu mocku WebSocketu
```

## Odhad útraty na běh

Podle `dictation-stt-spike.md` 4.4 (ceny z ceníků 23. 11. 2026); 20 nahrávek iPhonu je ~40 min audia, OpenAI dostane díky VAD ~65 % z toho.

| Kandidát | 20 nahrávek, jeden běh | Celé měření (~90 min audia) |
|---|---|---|
| `openai` | ~0,12 USD | ~0,26 USD |
| `openai-live` | ~0,44 USD | ~0,99 USD |
| `mai` | ~0,36 USD | ~0,81 USD |
| `soniox` | ~0,08 USD | ~0,19 USD |
| `speechmatics` | ~0,53 USD (kredit) | ~1,20 USD (kredit) |

Jedna nahrávka (~2 min) stojí 0,01 až 0,03 USD. Strop měření je 10 USD. Zapsat do deníku útraty (OpenAI zvlášť).

## Co se nepodařilo ověřit bez klíčů

Skutečné odpovědi Soniox, Speechmatics, OpenAI a MAI. Adaptéry Soniox a Speechmatics jsou psané podle dokumentace a ověřené proti mocku.
Nepotvrzeno v dokumentaci: cesta EU endpointu Soniox (použit stejný `/transcribe-websocket`), podpora `conversation_config` a češtiny
u zvoleného modelu Speechmatics (`cs` závisí na smlouvě) a zda `max_endpoint_delay_ms` odpovídá tichu 700 ms stejně jako ostatní.
Pojistka OpenAI utíná v okamžiku limitu, ne v nejtišším rámci poslední sekundy (zvuk už je odeslaný), viz `turn-vad.ts`.
