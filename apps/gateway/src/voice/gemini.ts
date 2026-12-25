import { createSign } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { createInterface } from 'node:readline';
import { Readable } from 'node:stream';
import type { SpeechSynthesizer } from './speech.ts';

const issuer = 'https://oauth2.googleapis.com/token';
const encode = (value: object) => Buffer.from(JSON.stringify(value)).toString('base64url');

export function googleSpeech(path: string): SpeechSynthesizer {
  const { project_id, client_email, private_key } = JSON.parse(readFileSync(path, 'utf8'));
  if (!project_id || !client_email || !private_key) throw new Error('Neúplný servisní účet pro hlas.');
  const url = 'https://aiplatform.eu.rep.googleapis.com/v1/projects/' + encodeURIComponent(project_id) +
    '/locations/eu/publishers/google/models/gemini-3.8-flash-lite-tts:streamGenerateContent?alt=sse';
  let cached: { token: string; until: number } | undefined;

  async function accessToken(signal: AbortSignal) {
    const iat = Math.floor(Date.now() / 1000);
    if (cached && cached.until > iat + 60) return cached.token;
    const unsigned = encode({ alg: 'RS256', typ: 'JWT' }) + '.' + encode({
      iss: client_email, scope: 'https://www.googleapis.com/auth/cloud-platform', aud: issuer, iat, exp: iat + 3600,
    });
    const assertion = unsigned + '.' + createSign('RSA-SHA256').update(unsigned).sign(private_key).toString('base64url');
    const result = await fetch(issuer, {
      method: 'POST', signal, redirect: 'error',
      body: new URLSearchParams({ grant_type: 'urn:ietf:params:oauth:grant-type:jwt-bearer', assertion }),
    });
    if (!result.ok) throw new Error('Přihlášení syntézy selhalo.');
    const data = await result.json() as { access_token: string; expires_in: number };
    if (!data.access_token) throw new Error('Chybí token pro syntézu.');
    cached = { token: data.access_token, until: iat + data.expires_in };
    return data.access_token;
  }

  return async function* ({ text, voice, signal }) {
    const response = await fetch(url, {
      signal, method: 'POST', redirect: 'error',
      headers: { authorization: 'Bearer ' + await accessToken(signal), 'content-type': 'application/json' },
      body: JSON.stringify({
        contents: [{ role: 'user', parts: [{ text }] }],
        generationConfig: { responseModalities: ['AUDIO'], speechConfig: { languageCode: 'cs-CZ', voiceConfig: { voice } } },
      }),
    });
    if (!response.ok || !response.body) throw new Error('Syntéza není dostupná.');
    yield* speechFrames(Readable.from(response.body));
  };
}

type Event = { error?: unknown; candidates?: { content?: { parts?: { inlineData?: { data?: string } }[] } }[] };

/** SSE hranice jsou prázdné řádky, nikoli síťové pakety. */
export async function* speechFrames(input: Readable) {
  const lines = createInterface({ input, crlfDelay: Infinity });
  let data: string[] = [];
  try {
    for await (const line of lines) {
      if (line.startsWith('data:')) data.push(line.slice(5).trimStart());
      if (line || !data.length) continue;
      const event = JSON.parse(data.join('\n')) as Event;
      data = [];
      if (event.error) throw new Error('Přerušená syntéza.');
      for (const part of event.candidates?.[0]?.content?.parts ?? []) {
        if (part.inlineData?.data) yield Buffer.from(part.inlineData.data, 'base64');
      }
    }
    if (data.length) throw new Error('Neúplná událost syntézy.');
  } finally {
    lines.close();
    input.destroy();
  }
}
