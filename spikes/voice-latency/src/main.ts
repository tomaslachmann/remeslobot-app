// Spike #18: telefonní hovor s Bárou a měření latence.
// Spuštění: node src/main.ts  (127.0.0.1:8788; VOICE_MODE=echo|model, VOICE_SPEECH=talk|socket|none)
// Režim i syntézu jde přepnout i v answer_url: …/answer?mode=model&speech=talk
import { createServer } from 'node:http';
import { WebSocketServer } from 'ws';
import { CallSession } from './call/call-session.ts';
import { settings } from './config/settings.ts';
import { routes } from './http/routes.ts';
import { openJournal } from './metrics/journal.ts';
import { replyStrategy } from './reply/registry.ts';
import { speechOutput } from './speech/registry.ts';

const journal = openJournal();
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
    const call = url.searchParams.get('call') || null;
    try {
      new CallSession({
        socket: ws,
        call,
        reply: replyStrategy(url.searchParams.get('mode') ?? settings.mode),
        speech: speechOutput(url.searchParams.get('speech') ?? settings.speech),
        journal,
      });
    } catch (error) {
      journal.write({ type: 'socket_error', call, reason: (error as Error).message });
      ws.close(1011, 'bad parameters');
    }
  });
});

server.listen(settings.port, settings.host, () => {
  console.log(`Bára spike #18 poslouchá na http://${settings.host}:${settings.port}, deník ${journal.file}`);
});
