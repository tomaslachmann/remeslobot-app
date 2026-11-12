// SSE z Gemini API: Interactions posílá bloky oddělené `\n\n`, streamGenerateContent `\r\n\r\n`. Sjednotí konce
// řádků a události čte sdílený parser ze s2s (brains/sse.ts, jen čtení).
import { sseEvents } from '../../../voice-s2s/src/brains/sse.ts';

export function geminiEvents(body: ReadableStream<Uint8Array>): AsyncGenerator<Record<string, any>> {
  const normalized = body
    .pipeThrough(new TextDecoderStream() as unknown as ReadableWritablePair<string, Uint8Array>)
    .pipeThrough(new TransformStream<string, string>({ transform: (chunk, out) => out.enqueue(chunk.replace(/\r/g, '')) }))
    .pipeThrough(new TextEncoderStream());
  return sseEvents(normalized);
}

/** POST na Gemini API s klíčem v hlavičce; chyba HTTP i s tělem odpovědi (bez klíče). */
export async function geminiPost(url: string, key: string, body: unknown, signal?: AbortSignal): Promise<ReadableStream<Uint8Array>> {
  const response = await fetch(url, { method: 'POST', signal: signal ?? null, headers: { 'x-goog-api-key': key, 'content-type': 'application/json' }, body: JSON.stringify(body) });
  if (!response.ok || response.body === null) {
    const text = await response.text();
    let message = text;
    try {
      message = String((JSON.parse(text) as { error?: { message?: string } }).error?.message ?? text);
    } catch {}
    throw new Error(`Gemini HTTP ${response.status}: ${message.replace(/\s+/g, ' ').slice(0, 600)}`);
  }
  return response.body;
}
