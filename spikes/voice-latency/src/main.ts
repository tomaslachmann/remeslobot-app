// Spike #18: telefonní hovor s Bárou a měření latence.
// Spuštění: node src/main.ts  (127.0.0.1:8788). Volby hovoru v answer_url (výchozí v config/settings.ts):
//   mode=echo|model  speech=talk|azure|openai|socket|none  voice=<hlas syntézy>
//   stt=deepgram|azure|openai|openai-live  compare=<další přepisy čárkou>  hints=1  endpointing=<ms>  bridge=1
import { createServer } from 'node:http';
import { WebSocketServer } from 'ws';
import { CallSession } from './call/call-session.ts';
import { callOptions } from './call/options.ts';
import { settings } from './config/settings.ts';
import { routes } from './http/routes.ts';
import { openJournal } from './metrics/journal.ts';
import { replyStrategy } from './reply/registry.ts';
import { speechOutput } from './speech/registry.ts';

const journal = openJournal();
// Spike běží bez dozoru během hovorů: chyba jednoho hovoru nesmí shodit server.
process.on('uncaughtException', (error) => journal.write({ type: 'uncaught', reason: error.message, stack: error.stack?.slice(0, 500) }));
process.on('unhandledRejection', (error) => journal.write({ type: 'uncaught', reason: String(error) }));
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
      const options = callOptions(url.searchParams);
      new CallSession({
        socket: ws,
        call,
        options,
        reply: replyStrategy(options.mode),
        speech: speechOutput(options.speech),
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
