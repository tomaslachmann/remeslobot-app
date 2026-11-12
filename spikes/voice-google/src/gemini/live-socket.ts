// WebSocket k Gemini Live API (BidiGenerateContent): první zpráva `setup`, pak se čeká na `setupComplete`;
// zprávy poslané dřív čekají ve frontě. Server posílá JSON i v binárních rámcích. Klíč jde v hlavičce
// x-goog-api-key (ne v URL, ať se neobjeví v logu). Reference: aistudio.google.com/api-reference/live.
import WebSocket from 'ws';
import { gemini } from '../config/gemini.ts';
import { geminiKey } from './key.ts';

export type LiveMessage = { [key: string]: any };

export type LiveHandlers = {
  /** Server přijal setup (setupComplete). */
  ready?(): void;
  message(message: LiveMessage, at: number): void;
  closed(code: number, reason: string): void;
  failed(reason: string): void;
};

export class LiveSocket {
  readonly #socket: WebSocket;
  readonly #queue: string[] = [];
  #ready = false;

  constructor(setup: Record<string, unknown>, handlers: LiveHandlers) {
    this.#socket = new WebSocket(gemini.liveUrl, { headers: { 'x-goog-api-key': geminiKey() } });
    this.#socket.on('open', () => this.#socket.send(JSON.stringify({ setup })));
    this.#socket.on('message', (data) => {
      const at = Date.now();
      let message: LiveMessage;
      try {
        message = JSON.parse(data.toString()) as LiveMessage;
      } catch (error) {
        handlers.failed(`zpráva není JSON: ${(error as Error).message}`);
        return;
      }
      if (message.setupComplete !== undefined) {
        this.#ready = true;
        this.#queue.splice(0).forEach((body) => this.#socket.send(body));
        handlers.ready?.();
      }
      handlers.message(message, at);
    });
    this.#socket.on('close', (code, reason) => handlers.closed(code, reason.toString().slice(0, 300)));
    this.#socket.on('error', (error) => handlers.failed(error.message));
    this.#socket.on('unexpected-response', (_request, response) => {
      let body = '';
      response.on('data', (chunk: Buffer) => (body += chunk.toString()));
      response.on('end', () => handlers.failed(`HTTP ${response.statusCode}: ${body.slice(0, 300)}`));
    });
  }

  send(message: LiveMessage): void {
    const body = JSON.stringify(message);
    if (this.#ready && this.#socket.readyState === WebSocket.OPEN) this.#socket.send(body);
    else if (!this.#ready && this.#socket.readyState <= WebSocket.OPEN) this.#queue.push(body);
  }

  close(): void {
    if (this.#socket.readyState === WebSocket.OPEN || this.#socket.readyState === WebSocket.CONNECTING) this.#socket.close(1000);
  }
}

/** Setup pro Live: model, hlas, systémové instrukce a volitelně další pole (nástroje, VAD, přepisy). */
export function liveSetup(model: string, voice: string, instructions: string, extra: Record<string, unknown> = {}): Record<string, unknown> {
  const thinkingLevel = gemini.liveThinking[model];
  return {
    model: `models/${model}`,
    generationConfig: {
      responseModalities: ['AUDIO'],
      speechConfig: { voiceConfig: { prebuiltVoiceConfig: { voiceName: voice } } },
      ...(thinkingLevel === undefined ? {} : { thinkingConfig: { thinkingLevel } }),
    },
    systemInstruction: { parts: [{ text: instructions }] },
    ...extra,
  };
}

/** Zvukové části z `serverContent.modelTurn` (base64 PCM 24 kHz). */
export function audioParts(message: LiveMessage): Buffer[] {
  const parts: any[] = message.serverContent?.modelTurn?.parts ?? [];
  return parts.filter((part) => typeof part.inlineData?.data === 'string').map((part) => Buffer.from(part.inlineData.data, 'base64'));
}
