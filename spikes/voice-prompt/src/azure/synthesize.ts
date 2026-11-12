// Azure TTS přes REST jako ve voice-s2s (src/speech/azure/rest-synth.ts), ale celé WAV najednou a s hotovým
// SSML: varianta b) vkládá do <prosody> fragment s whitelistem značek, proto se SSML skládá tady.
// Klíč a region čte sdílená čtečka .env za běhu; nikam se nevypisují. Počítá účtované znaky (vše kromě
// <speak> a <voice>, podle Azure „Pricing note“).
import { secret } from '../../../voice-latency/src/config/env.ts';

export const VOICE = 'cs-CZ-VlastaNeural';
export const RATE = '+15%';

let billedChars = 0;
export const azureBilledChars = (): number => billedChars;

/** Zkrácené ticho na začátku a konci syntézy (výchozí Vlasta: ~100–170 ms na začátku, ~750 ms na konci věty). */
export const TRIMMED_SILENCE = '<mstts:silence type="Leading-exact" value="0ms"/><mstts:silence type="Tailing-exact" value="250ms"/>';

/** SSML s tempem; `fragment` je už platné XML (escapovaný text nebo text se značkami z whitelistu), `silence` třeba TRIMMED_SILENCE. */
export function wrapSsml(fragment: string, rate = RATE, silence = ''): string {
  return `<speak version="1.0" xmlns="http://www.w3.org/2001/10/synthesis" xmlns:mstts="https://www.w3.org/2001/mstts" xml:lang="cs-CZ"><voice name="${VOICE}">${silence}<prosody rate="${rate}">${fragment}</prosody></voice></speak>`;
}

export const escapeXml = (text: string): string =>
  text.replace(/[&<>"']/g, (char) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&apos;' })[char]!);

/** Billed = SSML bez obalu <speak> a <voice> (tagy uvnitř se platí). */
const billed = (ssml: string): number => ssml.slice(ssml.indexOf('>', ssml.indexOf('<voice')) + 1, ssml.lastIndexOf('</voice>')).length;

/** WAV PCM 16 kHz mono; při HTTP chybě vyhodí text chyby (Azure vrací 400 pro neplatné SSML). */
export async function synthesizeWav(ssml: string): Promise<Buffer> {
  const response = await fetch(`https://${secret('AZURE_SPEECH_REGION')}.tts.speech.microsoft.com/cognitiveservices/v1`, {
    method: 'POST',
    headers: {
      'Ocp-Apim-Subscription-Key': secret('AZURE_SPEECH_KEY'),
      'Content-Type': 'application/ssml+xml',
      'X-Microsoft-OutputFormat': 'riff-16khz-16bit-mono-pcm',
      'User-Agent': 'remeslobot-spike-18-prompt',
    },
    body: ssml,
  });
  if (!response.ok) throw new Error(`Azure TTS HTTP ${response.status}: ${(await response.text()).slice(0, 300)}`);
  billedChars += billed(ssml);
  return Buffer.from(await response.arrayBuffer());
}
