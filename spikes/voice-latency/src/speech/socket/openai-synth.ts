// OpenAI TTS (POST /v1/audio/speech) podle dokumentace OpenAI: response_format `pcm` = 24 kHz,
// 16 bit little-endian bez hlavičky, odpověď se streamuje (chunked); převzorkuje se na 16 kHz pro Vonage.
// Pozor: gpt-4o-mini-tts je podle dokumentace zastaralý a skončí 6. 1. 2027.
// Klíč OPENAI_API_KEY se čte za běhu a nikam se nevypisuje.
import { Agent, request } from 'node:https';
import type { IncomingMessage } from 'node:http';
import { Resampler } from '../../audio/resample.ts';
import { secret } from '../../config/env.ts';
import { settings } from '../../config/settings.ts';
import type { SynthesisOptions, Synthesizer } from './synthesizer.ts';

const agent = new Agent({ keepAlive: true, keepAliveMsecs: 10_000, maxSockets: 4 });

function call(method: 'GET' | 'POST', path: string, body: string, signal: AbortSignal): Promise<IncomingMessage> {
  return new Promise((resolve, reject) => {
    const req = request(
      {
        agent,
        method,
        host: 'api.openai.com',
        path,
        headers: {
          authorization: `Bearer ${secret('OPENAI_API_KEY')}`,
          ...(body ? { 'content-type': 'application/json', 'content-length': Buffer.byteLength(body) } : {}),
        },
        signal,
      },
      resolve,
    );
    req.on('error', reject);
    req.end(body || undefined);
  });
}

export const openaiSynth: Synthesizer = {
  async *stream(text: string, options: SynthesisOptions) {
    const body = JSON.stringify({
      model: settings.openai.ttsModel,
      input: text,
      voice: options.voice ?? settings.openai.voice,
      instructions: settings.openai.instructions,
      response_format: 'pcm',
    });
    const response = await call('POST', '/v1/audio/speech', body, options.signal);
    if (response.statusCode !== 200) {
      let error = '';
      for await (const chunk of response) error += chunk;
      throw new Error(`OpenAI TTS HTTP ${response.statusCode}: ${error.slice(0, 200)}`);
    }
    const resampler = new Resampler(24_000, 16_000);
    for await (const chunk of response) {
      const pcm = resampler.push(chunk as Buffer);
      if (pcm.length > 0) yield pcm;
    }
  },

  /** Seznam modelů nic nestojí a otevře TLS spojení pro první větu. */
  async prewarm() {
    const response = await call('GET', '/v1/models', '', AbortSignal.timeout(5_000));
    response.resume();
  },
};
