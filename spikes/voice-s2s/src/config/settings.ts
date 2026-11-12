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
  /**
   * Ukládání na straně OpenAI, ať jsou hovory vidět na platform.openai.com (vypnutí OPENAI_STORE=0):
   * GPT-Live `session.store` (nahrávka 30 dní, fork), Realtime `tracing` (Traces). Responses delegation
   * pole `store` nemá (reference ResponsesDelegationConfig, 12. 11. 2026).
   */
  openAiStore: process.env.OPENAI_STORE !== '0',
  greeting: 'Dobrý den, tady Bára, asistentka řemeslníka. Co pro vás můžu udělat?',
  /**
   * Hostitel OpenAI podle `?region=` (výchozí global). EU = regionální zpracování (data residency):
   * podle guides/your-data podporuje /v1/realtime, /v1/live/sessions i /v1/responses, ale chce schválený
   * projekt (MAM/ZDR) a účtuje se +10 % u modelů vydaných od 5. 3. 2026 (pricing).
   */
  openAiHosts: { global: 'api.openai.com', eu: 'eu.api.openai.com' } as Record<string, string>,
  /** Příplatek za regionální zpracování (horní mez: dokumentace neuvádí data vydání našich modelů). */
  euUplift: 1.1,
  live: {
    path: '/v1/live/sessions',
    model: process.env.VOICE_LIVE_MODEL ?? 'gpt-live-1',
    voice: process.env.VOICE_LIVE_VOICE ?? 'marin',
    /** GPT-Live umí PCM 16 kHz, takže zvuk z Vonage jde bez převzorkování. */
    rate: 16_000,
    /** Prázdné = výchozí chování GPT-Live (automatické překlenutí bez zpoždění). */
    acknowledgementDelayMs: process.env.VOICE_LIVE_ACK_DELAY ? Number(process.env.VOICE_LIVE_ACK_DELAY) : null,
    /** Cena podle stránky modelu gpt-live-1 (11. 11. 2026): $0.05 za minutu, účtováno po sekundách. */
    usdPerMinute: 0.05,
  },
  /** Backend GPT-Live v režimu live-oai (Responses delegation); `?backend=` přebije model. */
  responsesBackend: {
    model: process.env.VOICE_OAI_BACKEND ?? 'gpt-6-luna',
    /** Haiku v režimu A běží bez přemýšlení, proto pro férové srovnání `none`. */
    reasoningEffort: process.env.VOICE_OAI_EFFORT ?? 'none',
    maxOutputTokens: number('VOICE_OAI_MAX_TOKENS', 600),
    /** Ceny za 1M tokenů ze stránek modelů (12. 11. 2026). */
    usdPerMillion: {
      'gpt-6-luna': { input: 0.1, cached: 0.01, output: 0.5 },
      'gpt-5.6-luna': { input: 0.2, cached: 0.02, output: 1.2 },
    } as Record<string, { input: number; cached: number; output: number }>,
  },
  realtime: {
    path: '/v1/realtime',
    model: process.env.VOICE_RT_MODEL ?? 'gpt-realtime-2.1',
    voice: process.env.VOICE_RT_VOICE ?? 'marin',
    /** Realtime umí jen PCM 24 kHz (nebo G.711 8 kHz), proto převzorkování 16 ↔ 24 kHz. */
    rate: 24_000,
    transcriptionModel: process.env.VOICE_RT_STT ?? 'gpt-transcribe',
    silenceMs: number('VOICE_RT_SILENCE_MS', 500),
    reasoningEffort: process.env.VOICE_RT_EFFORT ?? 'low',
    /** Ceny za 1M tokenů ze stránek modelů (11. a 12. 11. 2026); `?model=` v answer_url vybere model. */
    usdPerMillion: {
      'gpt-realtime-2.1': { textIn: 4, textCached: 0.4, textOut: 24, audioIn: 32, audioCached: 0.4, audioOut: 64 },
      'gpt-realtime-2.1-mini': { textIn: 0.6, textCached: 0.06, textOut: 2.4, audioIn: 10, audioCached: 0.3, audioOut: 20 },
    } as Record<string, { textIn: number; textCached: number; textOut: number; audioIn: number; audioCached: number; audioOut: number }>,
    /** gpt-transcribe: $0.0045 za minutu. */
    transcriptionUsdPerMinute: 0.0045,
  },
  /** Hybrid `tts=azure`: hlas a cena Azure Neural TTS (S0 pay-as-you-go, $15 za 1M znaků, odhad z 11. 11.). */
  azureTts: { voice: process.env.VOICE_AZURE_VOICE ?? 'cs-CZ-VlastaNeural', usdPerMillionChars: 15 },
  /** Haiku 5.5 podle apps/api/config/ai.php: $0.10 vstup, $0.50 výstup za 1M tokenů. */
  haikuUsdPerMillion: { input: 0.1, output: 0.5 },
  /**
   * Mozky pipeline přes Anthropic: ceny za 1M tokenů z apps/api/config/ai.php (zápis do cache 5 min) a
   * nejmenší přemýšlení podle ThinkingModes.php (Sonnet 5.5 `disabled` odmítá, nejméně `between_tools`).
   */
  anthropicBrains: {
    'claude-haiku-5-5': { thinking: 'disabled', usdPerMillion: { input: 0.1, output: 0.5, cacheRead: 0.01, cacheWrite: 0.125 } },
    'claude-sonnet-5-5': { thinking: 'between_tools', usdPerMillion: { input: 2.0, output: 10.0, cacheRead: 0.1, cacheWrite: 2.5 } },
  } as Record<string, { thinking: string; usdPerMillion: { input: number; output: number; cacheRead: number; cacheWrite: number } }>,
  backendMaxToolRounds: 5,
  /** 200 tokenů z voice-latency nestačí na volání record_inquiry se všemi údaji (useklo se na max_tokens). */
  backendMaxTokens: number('VOICE_BACKEND_MAX_TOKENS', 600),
} as const;
