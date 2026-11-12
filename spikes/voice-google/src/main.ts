// Spike #18 Google: hovor s Bárou přes Gemini Live API (jen Gemini API, žádný Vertex) a měření latence.
// Spuštění: node src/main.ts (127.0.0.1:8790). Answer URL: /answer?mode=gemini[&model=…][&barge=own|mai][&tools=customer][&greet=model]
// Most Vonage, hovor, deník, nástroje a profil jsou ze spikes/voice-s2s a voice-latency (jen čtení).
import './config/env.ts';
import { createServer } from 'node:http';
import { WebSocketServer } from 'ws';
import { openJournal } from '../../voice-latency/src/metrics/journal.ts';
import { prepareCall } from '../../voice-s2s/src/call/call.ts';
import { takeCall } from '../../voice-s2s/src/call/pending-calls.ts';
import { settings } from '../../voice-s2s/src/config/settings.ts';
import { CALL_OPTIONS } from '../../voice-s2s/src/modes/mode.ts';
import { routes } from './http/routes.ts';
import { voiceModeNamed } from './modes/registry.ts';

const journal = openJournal(settings.journalName);
const handle = routes(journal);
const server = createServer((request, response) => {
  handle(request, response).catch((error: Error) => {
    journal.write({ type: 'http_error', url: request.url, reason: error.message });
    if (!response.headersSent) response.writeHead(500).end();
  });
});
const sockets = new WebSocketServer({ noServer: true });

server.on('upgrade', (request, socket, head) => {
  const url = new URL(request.url ?? '/', 'http://localhost');
  if (url.pathname !== '/socket') return void socket.destroy();
  sockets.handleUpgrade(request, socket, head, (ws) => {
    const call = url.searchParams.get('call') || `anon-${Date.now()}`;
    try {
      const options = Object.fromEntries(CALL_OPTIONS.flatMap((name) => (url.searchParams.get(name) ? [[name, url.searchParams.get(name)!]] : [])));
      const pending = takeCall(call);
      const mode = voiceModeNamed(url.searchParams.get('mode') ?? settings.mode);
      (pending?.prepared ?? prepareCall({ call, mode, journal, options, profile: pending?.profile ?? null })).attach(ws);
    } catch (error) {
      journal.write({ type: 'socket_error', call, reason: (error as Error).message });
      ws.close(1011, 'bad parameters');
    }
  });
});

server.listen(settings.port, settings.host, () => {
  console.log(`Bára spike #18 Google poslouchá na http://${settings.host}:${settings.port}, deník ${journal.file}`);
});
