// NCCO pro příchozí hovor (stejný tvar jako spikes/voice-latency): nahrávka do konce hovoru (2 kanály,
// pro skutečnou latenci z nahrávky), pozdrav `talk` cs-CZ (bez něj při `greet=model`), pak `connect` na náš WebSocket L16 16 kHz.
import { settings } from '../config/settings.ts';

export function answerNcco(host: string, call: string, mode: string, options: Record<string, string>): object[] {
  const base = `https://${host}`;
  const params = { call, mode, ...options };
  const socket = new URL(`wss://${host}/socket`);
  socket.search = new URLSearchParams(params).toString();
  return [
    { action: 'record', format: 'wav', split: 'conversation', channels: 2, eventUrl: [`${base}/recording`] },
    // `greet=model`: pozdrav řekne model (s profilem jménem), pevný `talk` odpadá.
    ...(options.greet === 'model' ? [] : [{ action: 'talk', text: settings.greeting, language: 'cs-CZ' }]),
    {
      action: 'connect',
      eventUrl: [`${base}/event`],
      endpoint: [{ type: 'websocket', uri: socket.toString(), 'content-type': `audio/l16;rate=${settings.vonageRate}`, headers: params }],
    },
  ];
}
