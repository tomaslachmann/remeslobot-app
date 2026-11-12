// Kontrola bez poslechu: syntézu Vlasty přepíše Azure STT (REST pro krátké nahrávky, cs-CZ, format=detailed)
// a vrátí tvar `Lexical`, tedy slova, jak zazněla („dva tisíce pět set korun“), ne normalizovaná čísla.
// Jen pomůcka pro results.md; o kvalitě rozhoduje poslech. Klíč a region z .env za běhu.
import { secret } from '../../../voice-latency/src/config/env.ts';

let audioSeconds = 0;
export const sttAudioSeconds = (): number => audioSeconds;

export async function heardAs(wav: Buffer): Promise<string> {
  audioSeconds += (wav.length - 44) / 32_000;
  const response = await fetch(
    `https://${secret('AZURE_SPEECH_REGION')}.stt.speech.microsoft.com/speech/recognition/conversation/cognitiveservices/v1?language=cs-CZ&format=detailed`,
    {
      method: 'POST',
      headers: { 'Ocp-Apim-Subscription-Key': secret('AZURE_SPEECH_KEY'), 'Content-Type': 'audio/wav; codecs=audio/pcm; samplerate=16000' },
      body: new Uint8Array(wav),
    },
  );
  if (!response.ok) return `(STT HTTP ${response.status})`;
  const result = (await response.json()) as { RecognitionStatus: string; NBest?: { Lexical: string }[] };
  return result.NBest?.[0]?.Lexical ?? `(${result.RecognitionStatus})`;
}
