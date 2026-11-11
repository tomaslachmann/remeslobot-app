// NCCO pro příchozí hovor podle NCCO reference Vonage:
// `record` je asynchronní (nahrává do konce hovoru, split conversation, 2 kanály, wav),
// `talk` pozdrav cs-CZ, `connect` na WebSocket s audio/l16;rate=16000 (eventUrl musí být pole).
import { optionsQuery, type CallOptions } from '../call/options.ts';
import { settings } from '../config/settings.ts';

export type AnswerOptions = { host: string; call: string; options: CallOptions };

export function answerNcco({ host, call, options }: AnswerOptions): object[] {
  const base = `https://${host}`;
  const params = { call, ...optionsQuery(options) };
  const socket = new URL(`wss://${host}/socket`);
  socket.search = new URLSearchParams(params).toString();
  return [
    { action: 'record', format: 'wav', split: 'conversation', channels: 2, eventUrl: [`${base}/recording`] },
    { action: 'talk', text: settings.greeting, language: 'cs-CZ' },
    {
      action: 'connect',
      eventUrl: [`${base}/event`],
      endpoint: [{ type: 'websocket', uri: socket.toString(), 'content-type': 'audio/l16;rate=16000', headers: params }],
    },
  ];
}
