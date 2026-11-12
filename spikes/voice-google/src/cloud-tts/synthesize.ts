// Klient Google Cloud Text-to-Speech (REST `text:synthesize`, unary). Streaming `StreamingSynthesize` je jen gRPC,
// bez nových balíčků nejde. Odpověď je JSON s base64 zvukem; LINEAR16 přijde jako WAV, hlavičku odřízneme.
import { accessToken, cloudProjectId } from './auth.ts';

const BASE = 'https://texttospeech.googleapis.com/v1';

export type CloudTtsRequest = {
  text: string;
  /** Plné jméno hlasu: `cs-CZ-Chirp3-HD-Kore` (Chirp) nebo `Kore` s `model` (Gemini TTS). */
  voice: string;
  model?: string;
  /** Styl pro Gemini TTS (`input.prompt`), model ho nečte nahlas. */
  prompt?: string;
  languageCode?: string;
  speakingRate?: number;
  rate?: number;
};

export type CloudTtsResult = { pcm: Buffer; rate: number; firstByteMs: number; totalMs: number; chars: number };

/** Hlavička RIFF/WAV: najde chunk `data` a frekvenci; bez hlavičky vrátí vstup beze změny. */
function stripWav(audio: Buffer, fallbackRate: number): { pcm: Buffer; rate: number } {
  if (audio.toString('ascii', 0, 4) !== 'RIFF') return { pcm: audio, rate: fallbackRate };
  const rate = audio.readUInt32LE(24);
  let offset = 12;
  while (offset + 8 <= audio.length) {
    const id = audio.toString('ascii', offset, offset + 4);
    const size = audio.readUInt32LE(offset + 4);
    if (id === 'data') return { pcm: audio.subarray(offset + 8, size === 0xffffffff || offset + 8 + size > audio.length ? undefined : offset + 8 + size), rate };
    offset += 8 + size + (size % 2);
  }
  return { pcm: audio.subarray(44), rate };
}

/** Chyba HTTP i s tělem odpovědi (bez klíče). */
export class CloudTtsError extends Error {
  readonly status: number;
  constructor(status: number, message: string) {
    super(`Cloud TTS HTTP ${status}: ${message}`);
    this.status = status;
  }
}

export async function cloudSynthesize(request: CloudTtsRequest): Promise<CloudTtsResult> {
  const rate = request.rate ?? 24_000;
  const body = {
    input: { text: request.text, ...(request.prompt === undefined ? {} : { prompt: request.prompt }) },
    voice: { languageCode: request.languageCode ?? 'cs-CZ', name: request.voice, ...(request.model === undefined ? {} : { modelName: request.model }) },
    audioConfig: { audioEncoding: 'LINEAR16', sampleRateHertz: rate, ...(request.speakingRate === undefined ? {} : { speakingRate: request.speakingRate }) },
  };
  const authorization = `Bearer ${await accessToken()}`;
  const start = Date.now();
  const response = await fetch(`${BASE}/text:synthesize`, { method: 'POST', headers: { authorization, 'x-goog-user-project': cloudProjectId(), 'content-type': 'application/json' }, body: JSON.stringify(body) });
  const firstByteMs = Date.now() - start;
  const text = await response.text();
  const totalMs = Date.now() - start;
  if (!response.ok) {
    let message = text;
    try {
      message = String((JSON.parse(text) as { error?: { message?: string } }).error?.message ?? text);
    } catch {}
    throw new CloudTtsError(response.status, message.replace(/\s+/g, ' ').slice(0, 600));
  }
  const audio = Buffer.from(String((JSON.parse(text) as { audioContent?: string }).audioContent ?? ''), 'base64');
  return { ...stripWav(audio, rate), firstByteMs, totalMs, chars: request.text.length };
}
