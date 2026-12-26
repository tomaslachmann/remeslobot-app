import { createPrivateKey, createSign } from 'node:crypto';
import { createInterface } from 'node:readline';
import { Readable } from 'node:stream';
import type { ReadableStream } from 'node:stream/web';
import { SpeechFailed, type SpeechSynthesizer, type SpeechUsage } from '../speech.ts';

const issuer = 'https://oauth2.googleapis.com/token';
const hosts: Readonly<Record<string, string>> = { eu: 'aiplatform.eu.rep.googleapis.com', global: 'aiplatform.googleapis.com' };
const encode = (value: object) => Buffer.from(JSON.stringify(value)).toString('base64url');

export type ServiceAccount = { project_id: string; client_email: string; private_key: string };
export type GeminiSettings = { model: string; region: string; style: string };

function signingKey(pem: string) {
  try {
    const key = createPrivateKey(pem);
    if (key.asymmetricKeyType === 'rsa') return key;
  } catch {
    // Nepropagovat chybu obsahující údaje o klíči.
  }
  throw new Error('Neplatný klíč servisního účtu v GOOGLE_APPLICATION_CREDENTIALS.');
}

/** Gemini TTS přes Agent Platform. Styl jde mimo text, pokyn v textu by hlas přečetl nahlas (spike #18). */
export function geminiSpeech(account: ServiceAccount, { model, region, style }: GeminiSettings): SpeechSynthesizer {
  const { project_id, client_email, private_key } = account;
  if (!project_id || !client_email || !private_key) throw new Error('Neúplný servisní účet pro hlas.');
  const host = Object.hasOwn(hosts, region) ? hosts[region] : undefined;
  if (host === undefined) throw new Error(`Neznámý region hlasu VOICE_REGION (${Object.keys(hosts).join(', ')}).`);
  const key = signingKey(private_key);
  const url = `https://${host}/v1/projects/${encodeURIComponent(project_id)}/locations/${region}/publishers/google/models/${encodeURIComponent(model)}:streamGenerateContent?alt=sse`;
  let cached: { token: string; until: number } | undefined;

  async function accessToken(signal: AbortSignal) {
    const iat = Math.floor(Date.now() / 1000);
    if (cached && cached.until > iat + 60) return cached.token;
    const unsigned = encode({ alg: 'RS256', typ: 'JWT' }) + '.' + encode({
      iss: client_email, scope: 'https://www.googleapis.com/auth/cloud-platform', aud: issuer, iat, exp: iat + 3600,
    });
    const assertion = unsigned + '.' + createSign('RSA-SHA256').update(unsigned).sign(key).toString('base64url');
    const result = await fetch(issuer, {
      method: 'POST', signal, redirect: 'error',
      body: new URLSearchParams({ grant_type: 'urn:ietf:params:oauth:grant-type:jwt-bearer', assertion }),
    });
    if (!result.ok) throw new SpeechFailed('speech_token_failed', result.status);
    const data = await result.json() as { access_token?: string; expires_in: number };
    if (!data.access_token) throw new SpeechFailed('speech_token_failed');
    cached = { token: data.access_token, until: iat + data.expires_in };
    return data.access_token;
  }

  const synthesize: SpeechSynthesizer = async function* ({ text, voice, language, sampleRate, signal, observe }) {
    const response = await fetch(url, {
      signal, method: 'POST', redirect: 'error',
      headers: { authorization: 'Bearer ' + await accessToken(signal), 'content-type': 'application/json' },
      body: JSON.stringify({
        contents: [{ role: 'user', parts: [{ text, speechMetadata: { style } }] }],
        generationConfig: {
          responseModalities: ['AUDIO'],
          responseFormat: [{ audio: { mimeType: 'AUDIO_L16', sampleRate } }],
          speechConfig: { languageCode: language, voiceConfig: { voice } },
        },
      }),
    });
    if (!response.ok || !response.body) throw new SpeechFailed('speech_failed', response.status);
    // Rozečtené tělo ruší signál přímo: fetch v Node 22 na něj po úklidu paměti přestane reagovat (24 už ne).
    yield* speechFrames(Readable.fromWeb(response.body as ReadableStream, { signal }), observe);
  };

  // Zahřátí při začátku hovoru (#1011) bez placené syntézy.
  synthesize.warmup = async (signal) => {
    await accessToken(signal);
    // Po HEAD nebo bez dočteného těla fetch spojení zahodí a první věta by otevírala nové.
    const response = await fetch(`https://${host}/`, { signal, redirect: 'manual' });
    await response.arrayBuffer();
  };

  return synthesize;
}

type TokenDetail = { modality?: string; tokenCount?: number };
type Event = {
  error?: { code?: number };
  candidates?: { content?: { parts?: { inlineData?: { data?: string } }[] } }[];
  usageMetadata?: { promptTokensDetails?: TokenDetail[]; candidatesTokensDetails?: TokenDetail[] };
};

const tokens = (details: TokenDetail[] | undefined, modality: string) =>
  (details ?? []).reduce((total, detail) => total + (detail.modality === modality ? detail.tokenCount ?? 0 : 0), 0);

/** SSE hranice jsou prázdné řádky, nikoli síťové pakety. */
export async function* speechFrames(input: Readable, observe: (usage: SpeechUsage) => void) {
  const lines = createInterface({ input, crlfDelay: Infinity });
  let data: string[] = [];
  try {
    for await (const line of lines) {
      if (line.startsWith('data:')) data.push(line.slice(5).trimStart());
      if (line || !data.length) continue;
      const event = JSON.parse(data.join('\n')) as Event;
      data = [];
      if (event.error) throw new SpeechFailed('speech_failed', event.error.code);
      const usage = event.usageMetadata;
      if (usage) observe({ inputTokens: tokens(usage.promptTokensDetails, 'TEXT'), outputTokens: tokens(usage.candidatesTokensDetails, 'AUDIO') });
      for (const part of event.candidates?.[0]?.content?.parts ?? []) {
        if (part.inlineData?.data) yield Buffer.from(part.inlineData.data, 'base64');
      }
    }
    if (data.length) throw new SpeechFailed('speech_failed');
  } finally {
    lines.close();
    input.destroy();
  }
}
