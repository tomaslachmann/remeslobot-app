// Varianty Cloud TTS pro poslech a měření: registr, ne větvení. Chirp 3 HD má jméno `cs-CZ-Chirp3-HD-<hlas>`,
// Gemini TTS v Cloud TTS jméno hlasu + `model`. Ceny za 1M (cloud.google.com/text-to-speech/pricing, 13. 11. 2026).
import type { CloudTtsRequest } from '../../src/cloud-tts/synthesize.ts';

export type Variant = { label: string; spoken: string; request: (text: string) => CloudTtsRequest; usdPerMinute: number };

/** Chirp 3 HD: 30 $/1M znaků × 840 znaků/min. */
const chirp = (voice: string): Variant => ({
  label: `Chirp ${voice}`,
  spoken: `Chirp ${voice}`,
  request: (text) => ({ text, voice: `cs-CZ-Chirp3-HD-${voice}` }),
  usdPerMinute: (30 * 840) / 1e6,
});

export const CHIRP_VOICES = ['Kore', 'Aoede', 'Leda', 'Zephyr', 'Charon', 'Puck', 'Achernar', 'Autonoe', 'Callirrhoe', 'Despina', 'Erinome', 'Gacrux', 'Laomedeia', 'Pulcherrima', 'Sulafat', 'Vindemiatrix'];

/** Gemini TTS v Cloud TTS: audio tokeny 25/s, text zanedbáme (~1 token na znak). */
const STYLE = 'Klidná, přátelská česká telefonní asistentka, přirozené tempo.';
const gemini = (model: string, audioPerMillion: number, textPerMillion: number, prompt?: string): Variant => ({
  label: `${model} Kore${prompt === undefined ? '' : ' styl'}`,
  spoken: `${model.replace('gemini-', 'Gemini ').replace(/-/g, ' ')} Kore${prompt === undefined ? '' : ' se stylem'}`,
  request: (text) => ({ text, voice: 'Kore', model, ...(prompt === undefined ? {} : { prompt }) }),
  usdPerMinute: (1500 * audioPerMillion + 840 * textPerMillion) / 1e6,
});

export const GEMINI_VARIANTS: Variant[] = [
  gemini('gemini-2.5-flash-tts', 10, 0.5),
  gemini('gemini-2.5-flash-lite-preview-tts', 10, 0.5),
  gemini('gemini-3.1-flash-tts-preview', 20, 1),
  gemini('gemini-2.5-flash-tts', 10, 0.5, STYLE),
  gemini('gemini-3.1-flash-tts-preview', 20, 1, STYLE),
];

/** Starší hlasy ze seznamu cs-CZ (voices:list): Wavenet a Standard, 4 $/1M znaků. */
const legacy = (family: string): Variant => ({
  label: `${family} B`,
  spoken: `${family} B`,
  request: (text) => ({ text, voice: `cs-CZ-${family}-B` }),
  usdPerMinute: (4 * 840) / 1e6,
});

export const LEGACY_VARIANTS: Variant[] = [legacy('Wavenet'), legacy('Standard')];

export const CHIRP_VARIANTS: Variant[] = CHIRP_VOICES.map(chirp);
