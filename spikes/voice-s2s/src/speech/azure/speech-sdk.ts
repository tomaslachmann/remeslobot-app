// Azure Speech SDK (microsoft-cognitiveservices-speech-sdk 1.53.0) se do spiku neinstaluje: bere se
// jen pro čtení z node_modules spikes/voice-latency ve worktree spike-18 (tam ho používá Azure STT).
// Cesta jde přepsat VOICE_AZURE_SDK_DIR. Klíč a region se čtou z .env za běhu a nikam se nevypisují.
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';
import { secret } from '../../../../voice-latency/src/config/env.ts';
import { settings } from '../../config/settings.ts';

const sdkDir = process.env.VOICE_AZURE_SDK_DIR ?? fileURLToPath(new URL('../../../../../../spike-18/spikes/voice-latency/', import.meta.url));

// Typy SDK tu nejsou (balíček mimo spike), proto any jen na hranici s ním.
let loaded: any = null;
const sdk = (): any => (loaded ??= createRequire(`${sdkDir}package.json`)('microsoft-cognitiveservices-speech-sdk'));

/** Syntetizér na v2 WebSocketu (jediný endpoint s input text streamingem), raw 16 kHz, hlas z nastavení. */
export function openStreamingSynthesizer(): Promise<any> {
  const speech = sdk();
  const endpoint = new URL(`wss://${secret('AZURE_SPEECH_REGION')}.tts.speech.microsoft.com/cognitiveservices/websocket/v2`);
  const config = speech.SpeechConfig.fromEndpoint(endpoint, secret('AZURE_SPEECH_KEY'));
  config.speechSynthesisVoiceName = settings.azureTts.voice;
  config.speechSynthesisOutputFormat = speech.SpeechSynthesisOutputFormat.Raw16Khz16BitMonoPcm;
  const synthesizer = new speech.SpeechSynthesizer(config, null);
  return new Promise((resolve, reject) =>
    speech.Connection.fromSynthesizer(synthesizer).openConnection(() => resolve(synthesizer), (error: string) => reject(new Error(error))),
  );
}

export const textStreamRequest = (): any => {
  const speech = sdk();
  return new speech.SpeechSynthesisRequest(speech.SpeechSynthesisRequestInputType.TextStream);
};
