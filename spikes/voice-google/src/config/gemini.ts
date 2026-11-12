// Nastavení Gemini API (jen generativelanguage.googleapis.com, žádný Vertex). Modely, hlasy, formáty a ceny
// podle dokumentace aistudio.google.com/docs (live-api, live-api/capabilities, speech-generation, pricing),
// ověřeno 12. 11. 2026. Klíč čte jen src/gemini/key.ts.
const number = (name: string, fallback: number): number => {
  const raw = process.env[name];
  return raw === undefined || raw === '' ? fallback : Number(raw);
};

export type LivePrice = { textIn: number; audioIn: number; textOut: number; audioOut: number };

/** 30 předpřipravených hlasů; Live API bere stejnou sadu jako TTS (capabilities, speech-generation). */
export const GEMINI_VOICES = [
  'Zephyr', 'Puck', 'Charon', 'Kore', 'Fenrir', 'Leda', 'Orus', 'Aoede', 'Callirrhoe', 'Autonoe',
  'Enceladus', 'Iapetus', 'Umbriel', 'Algieba', 'Despina', 'Erinome', 'Algenib', 'Rasalgethi', 'Laomedeia', 'Achernar',
  'Alnilam', 'Schedar', 'Gacrux', 'Pulcherrima', 'Achird', 'Zubenelgenubi', 'Vindemiatrix', 'Sadachbia', 'Sadaltager', 'Sulafat',
] as const;

/** Ceny Live za 1M tokenů (pricing, 12. 11. 2026): 3.8 Live, 3.8 Extended Thinking a 3.1 Flash Live mají jednu tabulku. */
const live38: LivePrice = { textIn: 0.75, audioIn: 3.0, textOut: 4.5, audioOut: 12.0 };

export const gemini = {
  liveUrl: 'wss://generativelanguage.googleapis.com/ws/google.ai.generativelanguage.v1beta.GenerativeService.BidiGenerateContent',
  restBase: 'https://generativelanguage.googleapis.com/v1beta',
  /** Výchozí model W9; `?model=` v answer_url vybere jiný z liveModels. */
  liveModel: process.env.VOICE_GEMINI_MODEL ?? 'gemini-3.8-live',
  voice: process.env.VOICE_GEMINI_VOICE ?? 'Kore',
  /** Native audio modely Live API (capabilities); všechny umí jen výstup AUDIO. */
  livePrices: {
    'gemini-3.8-live': live38,
    'gemini-3.8-live-extended-thinking': live38,
    'gemini-3.1-flash-live-preview': live38,
    'gemini-2.5-flash-native-audio-preview-12-2025': { textIn: 0.5, audioIn: 3.0, textOut: 2.0, audioOut: 12.0 },
  } as Record<string, LivePrice>,
  /** Extended Thinking bez úrovně přemýšlení setup odmítne („Thinking level must be specified“). */
  liveThinking: { 'gemini-3.8-live-extended-thinking': 'low' } as Record<string, string>,
  /** Live: vstup PCM16 16 kHz (`audio/pcm;rate=16000`, bez převzorkování z Vonage), výstup PCM16 24 kHz. */
  inputRate: 16_000,
  outputRate: 24_000,
  /** Ticho na konec promluvy pro automatickou detekci aktivity (stejně jako server VAD Realtime). */
  silenceMs: number('VOICE_GEMINI_SILENCE_MS', 500),
  /** TTS modely, které podle speech-generation umí češtinu; ceny Standard za 1M tokenů do 31. 12. 2026. */
  ttsModels: {
    'gemini-3.8-flash-tts': { textIn: 0.5, audioOut: 9.0 },
    'gemini-3.8-flash-lite-tts': { textIn: 0.5, audioOut: 6.0 },
  } as Record<string, { textIn: number; audioOut: number }>,
  /** Anomálie TTS (log `tts_anomaly`): česky ~1,9 zvukového tokenu na znak (medián 54 vět 12. 11., rozptyl 1,5–2,5; 25 tokenů = 1 s); hlásí se nad 2× + 1 s. */
  ttsAnomaly: { tokensPerChar: 1.9, factor: 2, slackTokens: 25 },
  /** Výstup TTS: L16 24 kHz mono. */
  ttsRate: 24_000,
  /** Hlas Báry přes Gemini TTS (`&gvoice=`, `&gmodel=`, `&gapi=`). Výchozí Lite a `generate`: první zvuk 0,53 s proti 0,62 s (Flash) a ~2 s (Interactions), 12. 11. */
  tts: {
    model: process.env.VOICE_GEMINI_TTS_MODEL ?? 'gemini-3.8-flash-lite-tts',
    voice: process.env.VOICE_GEMINI_TTS_VOICE ?? 'Kore',
    api: process.env.VOICE_GEMINI_TTS_API ?? 'generate',
    /** Dělení textu na požadavky (`&gsplit=`, src/speech/segments). */
    split: process.env.VOICE_GEMINI_TTS_SPLIT ?? 'sentence',
    /** Styl pro `speech_metadata` (jen API interactions). */
    style: 'Rodilá česká mluvčí, spisovná čeština s přirozeným českým přízvukem a intonací, klidně a přátelsky do telefonu.',
  },
} as const;
