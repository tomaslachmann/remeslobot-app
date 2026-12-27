import { once } from 'node:events';
import { WebSocketServer, type RawData, type WebSocket } from 'ws';
import type { WireEvent } from '../session.ts';

type Reply = (type: string, body?: Record<string, unknown>) => void;
type Intercept = (command: WireEvent, reply: Reply, raw: (message: string | Buffer) => void) => boolean;

export type RealtimeServer = {
  url: string;
  authorization: (string | undefined)[];
  commands: WireEvent[];
  /** Kolik spojení klient ještě neukončil. */
  open(): number;
  close(): void;
};

/** Místní server, který na povely scénáře odpovídá tvarem Realtime. `intercept` vrátí true, když povel vyřídil sám. */
export async function realtimeServer(intercept: Intercept = () => false): Promise<RealtimeServer> {
  const server = new WebSocketServer({ port: 0, host: '127.0.0.1' });
  await once(server, 'listening');
  const { port } = server.address() as { port: number };
  const authorization: (string | undefined)[] = [];
  const commands: WireEvent[] = [];

  server.on('connection', (socket, request) => {
    authorization.push(request.headers.authorization);
    const reply: Reply = (type, body = {}) => socket.send(JSON.stringify({ type, event_id: 'event_1', ...body }));
    const answer = answers(reply);
    socket.on('message', (data: RawData) => {
      const command = JSON.parse(data.toString()) as WireEvent;
      commands.push(command);
      if (!intercept(command, reply, (message) => socket.send(message))) answer(command);
    });
    reply('session.created', { session: { id: 'sess_tajna', object: 'realtime.session', expires_at: 1, client_secret: { value: 'ek_tajny' } } });
  });

  return {
    url: `ws://127.0.0.1:${port}`, authorization, commands,
    open: () => server.clients.size,
    close() {
      for (const client of server.clients as Set<WebSocket>) client.terminate();
      server.close();
    },
  };
}

function answers(reply: Reply): (command: WireEvent) => void {
  let count = 0;
  let running: string | undefined;
  let heard = false;
  let asked = '';

  const start = () => {
    running = `resp_${++count}`;
    reply('response.created', { response: { id: running, conversation_id: 'conv_tajna', status: 'in_progress', output: [] } });
    return running;
  };
  const finish = (id: string, status: string, output: unknown[]) => {
    running = undefined;
    reply('response.done', { response: { id, status, output, usage: { total_tokens: 10 } } });
  };
  const text = (id: string) => {
    reply('response.output_text.delta', { response_id: id, item_id: `item_${id}`, delta: 'Ano.' });
    finish(id, 'completed', [{ type: 'message', id: `item_${id}` }]);
  };
  const error = (command: WireEvent, code: string) => reply('error', { error: { type: 'invalid_request_error', code, event_id: command.event_id } });

  function respond({ response }: WireEvent): void {
    const id = start();
    if (response.output_modalities?.[0] === 'audio') {
      reply('response.output_audio.delta', { response_id: id, delta: Buffer.alloc(9_600, 1).toString('base64') });
      finish(id, 'completed', [{ type: 'message' }]);
    } else if (response.tool_choice?.name) {
      const cut = response.max_output_tokens !== undefined;
      const call = { type: 'function_call', call_id: `call_${id}`, name: response.tool_choice.name, arguments: cut ? '{"text":"Bat' : '{"day":"středa"}' };
      reply('response.function_call_arguments.delta', { response_id: id, call_id: call.call_id, delta: call.arguments });
      reply('response.function_call_arguments.done', { response_id: id, ...call, type: 'response.function_call_arguments.done' });
      finish(id, cut ? 'incomplete' : 'completed', [call]);
    } else if (asked.includes('podrobně')) {
      // Dlouhý popis běží, dokud ho scénář nezruší.
      for (const delta of ['Nejdřív ', 'zavřeme ', 'vodu, ']) reply('response.output_text.delta', { response_id: id, item_id: `item_${id}`, delta });
    } else text(id);
  }

  return (command) => {
    switch (command.type) {
      case 'session.update': return reply('session.updated', { session: { id: 'sess_tajna', ...command.session } });
      case 'response.create': return respond(command);
      case 'response.cancel': return running && command.response_id === running ? finish(running, 'cancelled', []) : error(command, 'nothing_to_cancel');
      case 'conversation.item.create':
        asked = command.item.content?.[0].text ?? '';
        return reply('conversation.item.added', { item: command.item });
      case 'conversation.item.delete': return reply('conversation.item.deleted', { item_id: command.item_id });
      case 'conversation.item.truncate': return error(command, 'not_audio');
      case 'input_audio_buffer.append': {
        if (heard) return;
        heard = true;
        reply('input_audio_buffer.speech_started', { audio_start_ms: 0, item_id: 'item_caller' });
        reply('input_audio_buffer.speech_stopped', { audio_end_ms: 200, item_id: 'item_caller' });
        text(start());
        reply('conversation.item.input_audio_transcription.completed', { item_id: 'item_caller', transcript: 'Kolik u vás stojí výměna baterie?' });
      }
    }
  };
}
