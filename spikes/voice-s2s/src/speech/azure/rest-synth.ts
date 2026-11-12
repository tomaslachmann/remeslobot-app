// Azure TTS přes REST (`/cognitiveservices/v1`, raw-16khz-16bit-mono-pcm se čte po kouscích) s SSML včetně
// tempa řeči `<prosody rate="…">` (`?rate=`). Stejné posílání jako azureSynth ve voice-latency, ten je ale
// jen pro čtení a SSML bez prosody neumí rozšířit, proto vlastní kopie zde. Klíč a region z .env za běhu,
// nikam se nevypisují. Spojení drží keep-alive agent, předehřívá se prázdným požadavkem.
import type { IncomingMessage } from 'node:http';
import { Agent, request } from 'node:https';
import { secret } from '../../../../voice-latency/src/config/env.ts';

export type RestSynthesis = { text: string; voice: string; rate: string; silence?: string; signal: AbortSignal };

const agent = new Agent({ keepAlive: true, keepAliveMsecs: 10_000, maxSockets: 4 });

const escapeXml = (text: string) =>
  text.replace(/[&<>"']/g, (char) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&apos;' })[char]!);

/** SSML pro český text s tempem a tichem (silence.ts); vícejazyčný hlas jiného jazyka dostane <lang xml:lang="cs-CZ">. */
export function ssml(text: string, voice: string, rate: string, silence = ''): string {
  const spoken = `<prosody rate="${escapeXml(rate)}">${escapeXml(text)}</prosody>`;
  const body = voice.startsWith('cs-CZ-') ? spoken : `<lang xml:lang="cs-CZ">${spoken}</lang>`;
  return `<speak version="1.0" xmlns="http://www.w3.org/2001/10/synthesis" xmlns:mstts="https://www.w3.org/2001/mstts" xml:lang="cs-CZ"><voice name="${escapeXml(voice)}">${silence}${body}</voice></speak>`;
}

function post(body: string, signal: AbortSignal): Promise<IncomingMessage> {
  return new Promise((resolve, reject) => {
    const req = request(
      {
        agent,
        method: 'POST',
        host: `${secret('AZURE_SPEECH_REGION')}.tts.speech.microsoft.com`,
        path: '/cognitiveservices/v1',
        headers: {
          'Ocp-Apim-Subscription-Key': secret('AZURE_SPEECH_KEY'),
          'Content-Type': 'application/ssml+xml',
          'X-Microsoft-OutputFormat': 'raw-16khz-16bit-mono-pcm',
          'User-Agent': 'remeslobot-spike-18',
          'Content-Length': Buffer.byteLength(body),
        },
        signal,
      },
      resolve,
    );
    req.on('error', reject);
    req.end(body);
  });
}

export async function* synthesize({ text, voice, rate, silence, signal }: RestSynthesis): AsyncIterable<Buffer> {
  const response = await post(ssml(text, voice, rate, silence), signal);
  if (response.statusCode !== 200) {
    let error = '';
    for await (const chunk of response) error += chunk;
    throw new Error(`Azure TTS HTTP ${response.statusCode}${error ? `: ${error.slice(0, 200)}` : ''}`);
  }
  for await (const chunk of response) yield chunk as Buffer;
}

/** Prázdný požadavek bez SSML: Azure odmítne (bez znaků, bez útraty), ale spojení zůstane otevřené. */
export async function prewarm(): Promise<void> {
  const response = await post('', AbortSignal.timeout(5_000));
  response.resume();
}
