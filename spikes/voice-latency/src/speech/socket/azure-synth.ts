// Azure Speech TTS přes REST (`/cognitiveservices/v1`) s formátem raw-16khz-16bit-mono-pcm, který je
// podle dokumentace streamovací: tělo odpovědi se čte po kouscích a jde rovnou do WebSocketu Vonage.
// Spojení drží keep-alive agent a předehřívá se při otevření hovoru (TLS handshake mimo první větu).
// Klíč i region se čtou z .env za běhu a nikam se nevypisují.
import { Agent, request } from 'node:https';
import type { IncomingMessage } from 'node:http';
import { secret } from '../../config/env.ts';
import { settings } from '../../config/settings.ts';
import type { SynthesisOptions, Synthesizer } from './synthesizer.ts';

const agent = new Agent({ keepAlive: true, keepAliveMsecs: 10_000, maxSockets: 4 });

const escapeXml = (text: string) =>
  text.replace(/[&<>"']/g, (char) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&apos;' })[char]!);

/** SSML pro český text; vícejazyčný hlas jiného jazyka dostane <lang xml:lang="cs-CZ">. */
export function ssml(text: string, voice: string): string {
  const body = voice.startsWith('cs-CZ-') ? escapeXml(text) : `<lang xml:lang="cs-CZ">${escapeXml(text)}</lang>`;
  return `<speak version="1.0" xmlns="http://www.w3.org/2001/10/synthesis" xml:lang="cs-CZ"><voice name="${escapeXml(voice)}">${body}</voice></speak>`;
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

async function readError(response: IncomingMessage): Promise<string> {
  let text = '';
  for await (const chunk of response) text += chunk;
  return `Azure TTS HTTP ${response.statusCode}${text ? `: ${text.slice(0, 200)}` : ''}`;
}

export const azureSynth: Synthesizer = {
  async *stream(text: string, options: SynthesisOptions) {
    const response = await post(ssml(text, options.voice ?? settings.azure.voice), options.signal);
    if (response.statusCode !== 200) throw new Error(await readError(response));
    for await (const chunk of response) yield chunk as Buffer;
  },

  /** Prázdný požadavek bez SSML: Azure odmítne (bez znaků, bez útraty), ale spojení zůstane otevřené. */
  async prewarm() {
    const response = await post('', AbortSignal.timeout(5_000));
    response.resume();
  },
};
