# Rešerše: textový výstup pro Azure TTS, SSML pro cs-CZ, nápověda pro přepis (12. 11. 2026)

Zdroje jsou aktuální dokumentace přečtená 12. 11. 2026. Citace jsou doslovné a mají do 15 slov. Kde dokumentace něco neříká, je to uvedeno. Ověření sondou Vlasty je v `results.md`.

## 1. OpenAI Realtime: prompt pro hlas a textový výstup

Zdroj: [Prompting Realtime models](https://developers.openai.com/api/docs/guides/voice-prompting.md) (psáno pro gpt-realtime-2, model 2.1 se nezmiňuje) a [cookbook Realtime prompting guide](https://developers.openai.com/cookbook/examples/realtime_prompting_guide).

- **Struktura**: krátké oddíly s nadpisy. „Use short, labeled sections.“ Doporučené oddíly jsou Role and Objective, Personality and Tone, Language, Preambles, Verbosity, Tools, Unclear Audio, Entity Capture a Escalation. „Start simple. Do not over-prompt upfront.“ Starší část radí „Prefer bullets over paragraphs“.
- **Čísla a identifikátory**: „For numeric identifiers, read the value back digit by digit.“ Důvod: „Reading the value as a full number can hide errors.“ Při opravě: „If the user corrects one character or digit, repeat the full corrected value“.
- **Jazyk**: „Pin output to a target language if you see unwanted language switching.“ „Keep preambles, spoken bridges, tool-related messages, and final answers in the same language.“
- **Preambule před nástrojem**: „`gpt-realtime-2` generates preambles by default.“ Doporučení je „Use one short sentence.“ Dobrý příklad: „I'll look up your appointment details.“ Špatný: „Let me think about that for a second.“
- **Délka**: místo obecného „be concise“ podle typu tahu, např. „Direct answers: Use 1-2 short sentences.“ a „Clarifying questions: Ask one question at a time.“
- **Variabilita**: „Vary your responses so they don't sound robotic.“ a „Do not repeat the same sentence twice.“
- **Výslovnost**: „Reference Pronunciations“ v cookbooku: „Keep to a short list; update as you hear errors.“
- **Textový výstup pro externí TTS dokumentace neřeší.** O `output_modalities` je jen věta „set to ["text"] if you want text without audio“ ([realtime-conversations](https://developers.openai.com/api/docs/guides/realtime-conversations.md)). Nejblíž je vzor responder–thinker v cookbooku: „Text replies are not automatically good for speech“.
- **gpt-4o-mini-tts** `instructions` řídí jen přednes (accent, intonation, speed, tone), normalizaci textu ne ([text-to-speech](https://developers.openai.com/api/docs/guides/text-to-speech.md)). Model končí 6. 1. 2027.

Jiní dodavatelé k textu z LLM pro TTS:
- [Anthropic, prompting best practices](https://platform.claude.com/docs/en/build-with-claude/prompt-engineering/claude-prompting-best-practices.md): uvést důvod, třeba „Your response will be read aloud by a text-to-speech engine“. Kladný pokyn místo zákazu markdownu. Platí i „removing markdown from your prompt can reduce the volume of markdown“. Podle toho je oddíl a) psaný bez markdownu v pravidlech a s důvodem a příklady chyb Vlasty.
- [Deepgram, prompting voice agents](https://developers.deepgram.com/docs/prompting-voice-agents.md): „TTS reads characters literally“, „Data has to be written for the ear.“ a „One or two sentences per turn.“
- [ElevenLabs, TTS best practices](https://elevenlabs.io/docs/overview/capabilities/text-to-speech/best-practices): „you can add normalization instructions to the prompt“, „LLMs respond best to structured and explicit instructions.“
- [Cartesia, prompting tips](https://docs.cartesia.ai/build-with-cartesia/capability-guides/prompting-tips.md) radí opak: „Pass numbers, currency, dates… in conventional written form.“ Platí ale pro jejich vlastní normalizaci v angličtině. Vlasta česká data a telefony normalizuje špatně (sonda).

## 2. Azure Speech SSML pro cs-CZ

Zdroje: [pronunciation](https://learn.microsoft.com/en-us/azure/ai-services/speech-service/speech-synthesis-markup-pronunciation), [structure](https://learn.microsoft.com/en-us/azure/ai-services/speech-service/speech-synthesis-markup-structure), [voice](https://learn.microsoft.com/en-us/azure/ai-services/speech-service/speech-synthesis-markup-voice), [language support](https://learn.microsoft.com/en-us/azure/ai-services/speech-service/language-support?tabs=tts), [phonetic sets](https://learn.microsoft.com/en-us/azure/ai-services/speech-service/speech-ssml-phonetic-sets), [quotas](https://learn.microsoft.com/en-us/azure/ai-services/speech-service/speech-services-quotas-and-limits), [pricing note](https://learn.microsoft.com/en-us/azure/ai-services/speech-service/text-to-speech).

| Prvek | Dokumentace | Sonda Vlasty 12. 11. |
|---|---|---|
| `say-as` `characters`/`spell-out` | „supported for all text to speech locales.“ | „A7B“ → „a sedm b“ ✓ |
| `say-as` telephone, date, time, cardinal, ordinal, currency, address | podporované jen pro vyjmenované jazyky, **čeština mezi nimi není** | **telephone funguje** („sedm set sedmdesát sedm, sto dvacet tři…“), **date nefunguje** („14.11.“ dál jako čas) |
| `break` | strength x-weak 250 ms až x-strong 1 250 ms, time „from 0 to 20000 milliseconds“ | přijme ✓ |
| `mstts:silence` | Leading/Tailing/Sentenceboundary(-exact), 0–20000 ms | přijme ✓, zkrátí ticho na začátku a konci věty (results.md) |
| `emphasis` | „only available for these neural voices“: en-US Guy, Davis, Jane | Vlasta ne |
| `prosody` rate/pitch | rate 0,5–2×, pitch 0,5–1,5×; „Text to speech limits or substitutes values that aren't supported.“ | rate ✓, pitch ✓ (výstup se mění) |
| `prosody` range/contour | contour „doesn't work on single words and short phrases“ | Vlasta výstup prakticky nemění (stejná délka, téměř shodný signál) |
| `mstts:express-as` | cs-CZ Vlasta a Antonín: typ „Standard“, styly prázdné | nemá smysl |
| `phoneme` | `ipa` pro cs-CZ jde (phonetic sets mají sekci cs-CZ), `sapi` pro cs-CZ ne; neplatné SSML → HTTP 400 | IPA přijme ✓ |
| `sub alias` | omezení jazyka neuvedeno | přijme ✓ (model ale může alias rovnou napsat) |
| custom lexicon | `<lexicon uri>`, „limited to a maximum of 100 KB“, cache 15 min, jeden locale, Blob Storage | nezkoušeno |
| `lang xml:lang` | „Non-multilingual voices don't support the `<lang xml:lang>` element“ | jen pro vícejazyčné hlasy |

- **Platba**: platí se za „All markup… in the SSML format, except for `<speak>` and `<voice>` tags“, tedy i za `prosody`, `say-as` a `break` jako za znaky. Znaky lexikonu se neplatí.
- **Limity**: nejvýš 50 značek `voice`/`audio`, 10 minut zvuku na požadavek, 64 KB SSML na WebSocket. Limit počtu ostatních značek nenalezen.
- **Zkratky a jména**: `sub alias`, IPA `phoneme` nebo lexikon (alias má přednost před phoneme). Model ale zkratku může rovnou rozepsat, proto to řeší prompt.

### Text streaming (`azure=stream`) a hlasy
Zdroj: [lower latency, input text streaming](https://learn.microsoft.com/en-us/azure/ai-services/speech-service/how-to-lower-speech-synthesis-latency), [JS SpeechSynthesisRequest](https://learn.microsoft.com/en-us/javascript/api/microsoft-cognitiveservices-speech-sdk/speechsynthesisrequest), [.NET SpeechSynthesisRequest.Rate](https://learn.microsoft.com/en-us/dotnet/api/microsoft.cognitiveservices.speech.speechsynthesisrequest.rate).
- Text streaming „doesn't support SSML“ a vyžaduje v2 WebSocket.
- Tempo ani výšku stránka o streamingu nezmiňuje. JS SDK ale má na `SpeechSynthesisRequest` vlastnosti `rate`, `pitch`, `style`, `temperature`, `volume`, popsané jen jednou větou („Sets the pitch of the voice.“). **Ověřeno**: `request.rate = '+15%'` ve streamu funguje, odpověď je o 13 % kratší (results.md).
- Hlasy s cs-CZ: v tabulce jen `cs-CZ-VlastaNeural` a `cs-CZ-AntoninNeural` (Standard). HD (DragonHD) hlas pro češtinu neuveden a v seznamu hlasů našeho regionu žádný DragonHD není. Vícejazyčné hlasy uvádějí cs-CZ mezi jazyky pro `<lang>`: v dokumentaci výslovně Andrew, Ava, Brian, Emma (en-US), seznam hlasů našeho regionu (REST `voices/list`) má cs-CZ v `SecondaryLocaleList` u 57 vícejazyčných hlasů.

## 3. Nápověda pro přepis

- **OpenAI** ([realtime reference, AudioTranscription](https://developers.openai.com/api/reference/resources/realtime.md), [realtime-transcription](https://developers.openai.com/api/docs/guides/realtime-transcription.md), [transcription](https://developers.openai.com/api/docs/guides/transcription.md)):
  - `prompt` = „An optional text to guide the model's style or continue a previous audio segment.“ U `whisper-1` je to seznam klíčových slov, u gpt-4o a gpt-transcribe volný text.
  - Prompt popisuje nahrávku: „Use `prompt` to describe the recording or its setting.“ Neopakuje úlohu: „don't restate the transcription task“.
  - `keywords` (gpt-transcribe, gpt-live-transcribe): „Use `keywords` for product names, acronyms, and other literal terms“. Jsou to jen nápovědy: „Keywords are hints, not required output.“ Nesmí obsahovat `<`, `>` ani konec řádku.
  - gpt-transcribe v Realtime „automatically uses earlier transcribed turns as context.“ `gpt-live-transcribe` bere `languages`, ne `language`.
  - Číselný limit délky promptu dokumentace neuvádí.
  - Pro hybrid platí: Realtime 2.1 slyší zvuk sám. Přepis ovlivní jen deník a `history=text`, ne porozumění modelu.
- **MAI-Transcribe** ([mai-transcribe](https://learn.microsoft.com/en-us/azure/ai-services/speech-service/mai-transcribe), [llm-speech](https://learn.microsoft.com/en-us/azure/ai-services/speech-service/llm-speech)):
  - Vlastní prompt nemá (v tabulce „Custom prompting“ ❌).
  - Má phrase list (`phraseList.phrases`): „Terms are hints, not forced output.“
  - Jazyk `cs` podporují verze 1.5 a 2. `locales` je „very strong hint“.
- **Azure phrase list** ([improve-accuracy-phrase-list](https://learn.microsoft.com/en-us/azure/ai-services/speech-service/improve-accuracy-phrase-list)):
  - Funguje s real-time SDK, fast transcription a Voice Live.
  - U vícejazyčného rozpoznávání platí „limited to 200 phrases and 3,200 characters in total“.
  - **Pro cs-CZ nejasné**: tabulka custom speech u cs-CZ phrase list neuvádí. Výslovný zákaz ale není. Ověřit pokusem s MAI (ve voice-latency jde přes `hints` → `PhraseListGrammar`).
