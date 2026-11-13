import './config/proxy.ts';
// Spike #18 s2s: hovor s Bárou přes speech-to-speech OpenAI a měření latence.
// Spuštění: node src/main.ts (127.0.0.1:8789). Režim v answer_url: /answer?mode=live|live-oai|brain|voice[&model=…][&backend=…][&region=eu][&greet=model][&prewarm=0]
import './config/data-dir.ts';
import { createServer } from 'node:http';
import { WebSocketServer } from 'ws';
import { openJournal } from '../../voice-latency/src/metrics/journal.ts';
import { prepareCall } from './call/call.ts';
import { takeCall } from './call/pending-calls.ts';
import { settings } from './config/settings.ts';
import { routes } from './http/routes.ts';
import { CALL_OPTIONS } from './modes/mode.ts';
import { voiceModeNamed } from './modes/registry.ts';

const journal = openJournal(settings.journalName);
const server = createServer((request, response) => {
  routes(journal)(request, response).catch((error: Error) => {
    journal.write({ type: 'http_error', url: request.url, reason: error.message });
    if (!response.headersSent) response.writeHead(500).end();
  });
});
const sockets = new WebSocketServer({ noServer: true });

server.on('upgrade', (request, socket, head) => {
  const url = new URL(request.url ?? '/', 'http://localhost');
  if (url.pathname !== '/socket') {
    socket.destroy();
    return;
  }
  sockets.handleUpgrade(request, socket, head, (ws) => {
    const call = url.searchParams.get('call') || `anon-${Date.now()}`;
    try {
      const options = Object.fromEntries(CALL_OPTIONS.flatMap((name) => (url.searchParams.get(name) ? [[name, url.searchParams.get(name)!]] : [])));
      const pending = takeCall(call);
      const mode = voiceModeNamed(url.searchParams.get('mode') ?? settings.mode);
      const prepared = pending?.prepared ?? prepareCall({ call, mode, journal, options, profile: pending?.profile ?? null, callerNumber: pending?.callerNumber ?? null });
      prepared.attach(ws);
    } catch (error) {
      journal.write({ type: 'socket_error', call, reason: (error as Error).message });
      ws.close(1011, 'bad parameters');
    }
  });
});

server.listen(settings.port, settings.host, () => {
  console.log(`Bára spike #18 s2s poslouchá na http://${settings.host}:${settings.port}, deník ${journal.file}`);
});
