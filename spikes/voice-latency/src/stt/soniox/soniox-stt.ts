// Přepis Soniox stt-rt-v6 přes WebSocket podle https://docs.soniox.com/stt/api-reference/websocket-api (23. 11. 2026):
// první zpráva je JSON s konfigurací (model, pcm_s16le 16 kHz mono, language_hints, context.terms, endpoint detection),
// pak binární rámce; odpověď nese `tokens` s `start_ms`/`end_ms`/`is_final`. Finální tokeny se nemění, nefinální se v každé
// zprávě nahradí. Konec promluvy = speciální finální token `<end>`. Prázdný textový rámec ukončí stream, server pošle `finished`.
// Klíč SONIOX_API_KEY se čte z prostředí za běhu a nikam se nevypisuje. SONIOX_REGION=eu přepne na stt-rt.eu.soniox.com
// (přístup se žádá v konzoli; klíč musí být z EU projektu), jinak globální endpoint. SONIOX_URL přebije celou adresu (jen pro zkoušku proti lokálnímu mocku).
import WebSocket from 'ws';
import { secret } from '../../config/env.ts';
import type { TranscriberFactory } from '../transcriber.ts';

type Token = { text: string; start_ms?: number; end_ms?: number; is_final?: boolean };
type ServerMessage = { tokens?: Token[]; finished?: boolean; error_code?: number; error_type?: string; error_message?: string };

/** Kontext smí mít do 8 000 tokenů (~10 000 znaků); seznam se ořízne podle pořadí (nejdůležitější první). */
const MAX_CONTEXT_CHARS = 10_000;

export function limitTerms(terms: readonly string[], maxChars = MAX_CONTEXT_CHARS): string[] {
  const kept: string[] = [];
  let used = 0;
  for (const term of terms) {
    used += term.length + 4;
    if (used > maxChars) break;
    kept.push(term);
  }
  return kept;
}

export function sonioxStt(name: string, model: string): TranscriberFactory {
  return {
    name,
    open(handlers, options) {
      const host = process.env.SONIOX_REGION === 'eu' ? 'stt-rt.eu.soniox.com' : 'stt-rt.soniox.com';
      const socket = new WebSocket(process.env.SONIOX_URL ?? `wss://${host}/transcribe-websocket`, { headers: { authorization: `Bearer ${secret('SONIOX_API_KEY')}` } });
      const outbox: Buffer[] = [];
      let finalText = '';
      let segmentStart: number | null = null;
      let lastEnd = 0;
      let closing: ReturnType<typeof setTimeout> | undefined;

      const emitFinal = () => {
        const text = finalText.trim();
        if (text) handlers.transcript({ kind: 'final', text, start: segmentStart ?? 0, end: lastEnd, endOfUtterance: true });
        finalText = '';
        segmentStart = null;
      };

      socket.on('open', () => {
        const terms = limitTerms(options.hints);
        socket.send(
          JSON.stringify({
            model,
            audio_format: 'pcm_s16le',
            sample_rate: 16_000,
            num_channels: 1,
            language_hints: ['cs'],
            ...(terms.length > 0 ? { context: { terms } } : {}),
            enable_endpoint_detection: true,
            // Dokumentace: max_endpoint_delay_ms 500–3000 (výchozí 2000), nejdelší zpoždění konce promluvy.
            max_endpoint_delay_ms: Math.min(3000, Math.max(500, options.endpointingMs)),
          }),
        );
        handlers.note('stt_open', { model, host, terms: terms.length, terms_dropped: options.hints.length - terms.length });
        for (const chunk of outbox.splice(0)) socket.send(chunk);
      });

      socket.on('message', (raw) => {
        const message = JSON.parse(raw.toString()) as ServerMessage;
        if (message.error_code !== undefined) {
          handlers.failed(`Soniox: ${message.error_code} ${message.error_type ?? ''} ${(message.error_message ?? '').slice(0, 200)}`.trim());
          return;
        }
        let nonFinal = '';
        for (const token of message.tokens ?? []) {
          if (token.text === '<end>') {
            emitFinal();
            continue;
          }
          if (token.text === '<fin>') continue;
          if (token.start_ms !== undefined && segmentStart === null) segmentStart = token.start_ms / 1000;
          if (token.end_ms !== undefined) lastEnd = token.end_ms / 1000;
          if (token.is_final === true) finalText += token.text;
          else nonFinal += token.text;
        }
        const text = (finalText + nonFinal).trim();
        if (text) handlers.transcript({ kind: 'interim', text, start: segmentStart ?? 0, end: lastEnd, endOfUtterance: false });
        if (message.finished === true) {
          emitFinal();
          socket.close();
        }
      });
      socket.on('unexpected-response', (_request, response) => handlers.failed(`Soniox odmítl spojení: HTTP ${response.statusCode}`));
      socket.on('error', (error) => handlers.failed(`Soniox STT: ${error.message}`));

      return {
        send(audio) {
          if (socket.readyState === WebSocket.OPEN) socket.send(audio);
          else if (socket.readyState === WebSocket.CONNECTING) outbox.push(audio);
        },
        close() {
          if (socket.readyState === WebSocket.OPEN) socket.send('');
          // Server po `finished` zavře sám; pojistka, kdyby neodpověděl.
          closing = setTimeout(() => socket.close(), 4000);
          socket.once('close', () => clearTimeout(closing));
        },
      };
    },
  };
}
