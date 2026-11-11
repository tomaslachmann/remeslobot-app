// Nastavení spiku z proměnných prostředí (ne tajných). Výchozí hodnoty odpovídají zadání #18.
import { fileURLToPath } from 'node:url';

const number = (name: string, fallback: number): number => {
  const raw = process.env[name];
  return raw === undefined || raw === '' ? fallback : Number(raw);
};

export const settings = {
  host: process.env.VOICE_HOST ?? '127.0.0.1',
  port: number('VOICE_PORT', 8788),
  /** Výchozí režim odpovědi (`echo` | `model`); přebije ho `?mode=` v answer_url. */
  mode: process.env.VOICE_MODE ?? 'echo',
  /** Výchozí syntéza (`talk` | `socket` | `none`); přebije ji `?speech=` v answer_url. */
  speech: process.env.VOICE_SPEECH ?? 'talk',
  /** Pevná veřejná adresa; prázdné = hlavička Host z požadavku na /answer. */
  publicHost: process.env.VOICE_PUBLIC_HOST ?? '',
  dataDir: process.env.VOICE_DATA_DIR ?? fileURLToPath(new URL('../../data/', import.meta.url)),
  journalName: process.env.VOICE_JOURNAL ?? `calls-${new Date().toISOString().slice(0, 10)}.jsonl`,
  vonageApi: process.env.VONAGE_API_BASE ?? 'https://api.nexmo.com',
  /** Výchozí přepis; přebije ho `?stt=`. */
  stt: process.env.VOICE_STT ?? 'deepgram',
  /** Ticho na konec promluvy (Deepgram endpointing, Azure segmentace, OpenAI vlastní VAD); `?endpointing=`. */
  endpointingMs: number('VOICE_ENDPOINTING', 200),
  /**
   * Nápověda slovníku pro `?hints=1`: obecné řemeslné výrazy, které firma zná předem.
   * Jména volajících sem nepatří (předem je neznáme, test by nebyl férový).
   */
  hints: ['instalatér', 'elektrikář', 'obkladač', 'podlahář', 'sádrokarton', 'plovoucí podlaha', 'dlažba', 'obklady', 'bojler', 'kotel', 'kohoutek', 'baterie', 'odpad', 'jistič', 'zásuvka', 'rozvaděč', 'Bára'],
  /** Okamžité fráze pro `?bridge=1`, střídají se po výměnách. */
  bridgePhrases: ['Rozumím.', 'Mhm.', 'Dobře.'],
  deepgram: {
    model: process.env.VOICE_DG_MODEL ?? 'nova-3',
    language: process.env.VOICE_DG_LANGUAGE ?? 'cs',
    utteranceEndMs: number('VOICE_DG_UTTERANCE_END', 1000),
    smartFormat: (process.env.VOICE_DG_SMART_FORMAT ?? 'true') === 'true',
  },
  anthropic: {
    model: process.env.VOICE_MODEL ?? 'claude-haiku-5-5',
    // Stejná verze API jako překladač v apps/api (AnthropicTranslator::VERSION).
    version: '2026-10-21',
    maxTokens: number('VOICE_MODEL_MAX_TOKENS', 200),
  },
  openai: {
    ttsModel: process.env.VOICE_OPENAI_TTS_MODEL ?? 'gpt-4o-mini-tts',
    /** Dokumentace OpenAI doporučuje pro nejlepší kvalitu `marin` nebo `cedar`; `?voice=` přebije. */
    voice: process.env.VOICE_OPENAI_VOICE ?? 'marin',
    instructions: 'Mluv česky s přirozenou českou výslovností, klidně a přátelsky, jako milá recepční do telefonu. Přirozené tempo, žádný přízvuk.',
  },
  azure: {
    /** Výchozí hlas; přebije ho `?voice=` v answer_url (vícejazyčné hlasy dostanou <lang xml:lang="cs-CZ">). */
    voice: process.env.VOICE_AZURE_VOICE ?? 'cs-CZ-VlastaNeural',
  },
  greeting: 'Dobrý den, tady Bára, asistentka řemeslníka. Co pro vás můžu udělat?',
} as const;
