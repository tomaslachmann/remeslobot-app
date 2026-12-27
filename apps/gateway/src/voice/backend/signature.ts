import { createHmac } from 'node:crypto';

/** Hlavičky podpisu podle `signatures/voice-request.json`; `path` i `body` přesně tak, jak odejdou. */
export function signedHeaders(secret: string, path: string, body: string): Record<string, string> {
  const timestamp = String(Math.floor(Date.now() / 1000));

  return {
    'X-Voice-Timestamp': timestamp,
    'X-Voice-Signature': createHmac('sha256', secret).update(`${timestamp}\nPOST\n${path}\n${body}`).digest('hex'),
  };
}
