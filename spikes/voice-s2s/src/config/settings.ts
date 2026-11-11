// Nastavení spiku s2s z proměnných prostředí (ne tajných). Klíče čte jen src/openai/key.ts a sdílené moduly.
import { dataDir } from './data-dir.ts';

const number = (name: string, fallback: number): number => {
  const raw = process.env[name];
  return raw === undefined || raw === '' ? fallback : Number(raw);
};

export const settings = {
  host: process.env.VOICE_HOST ?? '127.0.0.1',
  port: number('VOICE_PORT', 8789),
  /** Výchozí režim (`live` | `brain` | `voice`); přebije ho `?mode=` v answer_url. */
  mode: process.env.VOICE_MODE ?? 'live',
  publicHost: process.env.VOICE_PUBLIC_HOST ?? '',
  dataDir: process.env.VOICE_DATA_DIR ?? dataDir,
  journalName: process.env.VOICE_JOURNAL ?? `s2s-${new Date().toISOString().slice(0, 10)}.jsonl`,
  /** Vonage WebSocket: L16 16 kHz po 20 ms (640 B), stejně jako spikes/voice-latency. */
  vonageRate: 16_000,
  /** Kolik zvuku posíláme do Vonage dopředu; víc = méně zadrhávání, ale pomalejší zmlknutí bez `clear`. */
  outboundLeadMs: number('VOICE_OUT_LEAD', 100),
  /** Hlasitost rámce volajícího, od které ho bereme jako řeč (dBFS), a ticho na konec promluvy. */
  callerOnsetDbfs: number('VOICE_CALLER_DBFS', -40),
  callerEndSilenceMs: number('VOICE_CALLER_END_MS', 400),
  greeting: 'Dobrý den, tady Bára, asistentka řemeslníka. Co pro vás můžu udělat?',
  live: {
    url: 'wss://api.openai.com/v1/live/sessions',
    model: process.env.VOICE_LIVE_MODEL ?? 'gpt-live-1',
    voice: process.env.VOICE_LIVE_VOICE ?? 'marin',
    /** GPT-Live umí PCM 16 kHz, takže zvuk z Vonage jde bez převzorkování. */
    rate: 16_000,
    /** Prázdné = výchozí chování GPT-Live (automatické překlenutí bez zpoždění). */
    acknowledgementDelayMs: process.env.VOICE_LIVE_ACK_DELAY ? Number(process.env.VOICE_LIVE_ACK_DELAY) : null,
    /** Cena podle stránky modelu gpt-live-1 (11. 11. 2026): $0.05 za minutu, účtováno po sekundách. */
    usdPerMinute: 0.05,
  },
  realtime: {
    url: 'wss://api.openai.com/v1/realtime',
    model: process.env.VOICE_RT_MODEL ?? 'gpt-realtime-2.1',
    voice: process.env.VOICE_RT_VOICE ?? 'marin',
    /** Realtime umí jen PCM 24 kHz (nebo G.711 8 kHz), proto převzorkování 16 ↔ 24 kHz. */
    rate: 24_000,
    transcriptionModel: process.env.VOICE_RT_STT ?? 'gpt-transcribe',
    silenceMs: number('VOICE_RT_SILENCE_MS', 500),
    reasoningEffort: process.env.VOICE_RT_EFFORT ?? 'low',
    /** Ceny gpt-realtime-2.1 za 1M tokenů (stránka modelu 11. 11. 2026). */
    usdPerMillion: { textIn: 4, textCached: 0.4, textOut: 24, audioIn: 32, audioCached: 0.4, audioOut: 64 },
    /** gpt-transcribe: $0.0045 za minutu. */
    transcriptionUsdPerMinute: 0.0045,
  },
  /** Haiku 5.5 podle apps/api/config/ai.php: $0.10 vstup, $0.50 výstup za 1M tokenů. */
  haikuUsdPerMillion: { input: 0.1, output: 0.5 },
  backendMaxToolRounds: 5,
  /** 200 tokenů z voice-latency nestačí na volání record_inquiry se všemi údaji (useklo se na max_tokens). */
  backendMaxTokens: number('VOICE_BACKEND_MAX_TOKENS', 600),
} as const;
