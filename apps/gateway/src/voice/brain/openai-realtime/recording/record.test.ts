import { once } from 'node:events';
import { mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, expect, it } from 'vitest';
import { limits, record } from './record.ts';
import type { RecordedLine } from './session.ts';
import { realtimeServer } from './testing/realtime-server.ts';

const KEY = 'tajny-klic-123';
const cleanup: (() => void)[] = [];

afterEach(() => cleanup.splice(0).forEach((clean) => clean()));

async function recorded(intercept?: Parameters<typeof realtimeServer>[0], caps = limits) {
  const server = await realtimeServer(intercept);
  const directory = mkdtempSync(join(tmpdir(), 'realtime-'));
  cleanup.push(server.close, () => rmSync(directory, { recursive: true }));
  const file = join(directory, 'events.jsonl');
  const output: string[] = [];
  const problems = await record(server.url, KEY, file, (line) => output.push(line), caps);
  const text = readFileSync(file, 'utf8');

  return { server, problems, output: output.join('\n'), text, lines: text.trimEnd().split('\n').map((line) => JSON.parse(line) as RecordedLine) };
}

it('odehraje celý scénář a zapíše oba směry jako JSONL', async () => {
  const { problems, output, text, lines, server } = await recorded();

  expect(problems).toEqual([]);
  expect(output).not.toContain('NE ');
  expect(text.endsWith('}\n')).toBe(true);
  for (const line of lines) {
    expect(Object.keys(line)).toEqual(['at', 'step', 'dir', 'event']);
    expect(line.event.type).toEqual(expect.any(String));
  }
  expect(lines.filter((line) => line.dir === 'out').map((line) => line.event.type)).toEqual(server.commands.map((command) => command.type));
  expect([...new Set(lines.map((line) => line.step))]).toEqual([
    'configure', 'text-answer', 'tool-call', 'tool-result', 'cut-arguments', 'cancel', 'truncate-text', 'replace-item',
    'nothing-to-cancel', 'caller-voice', 'spoken-turn',
  ]);
});

it('klíč jde jen do hlavičky, v nahrávce není ani on, ani údaje o relaci', async () => {
  const { server, text, output } = await recorded();

  expect(server.authorization).toEqual([`Bearer ${KEY}`]);
  for (const secret of [KEY, 'sess_tajna', 'conv_tajna', 'ek_tajny', 'expires_at']) expect(text + output).not.toContain(secret);
});

it('výsledek nástroje se vrátí k volání a promluva obsahuje zvuk z odpovědi modelu', async () => {
  const { server } = await recorded();

  expect(server.commands.find((command) => command.item?.type === 'function_call_output')?.item.call_id).toBe('call_resp_2');
  const sent = Buffer.concat(server.commands.filter((command) => command.type === 'input_audio_buffer.append')
    .map((command) => Buffer.from(command.audio, 'base64')));
  expect(sent.subarray(0, 9_600)).toEqual(Buffer.alloc(9_600, 1));
  expect(sent.length).toBe(9_600 + 72_000);
});

it('po stropu času skončí a zapíše, co stihl', async () => {
  const { problems, lines } = await recorded((command) => command.type === 'response.create', { ...limits, durationMs: 300 });

  expect(problems[0]).toBe('Krok text-answer: překročen strop 300 ms');
  expect(lines.at(-1)?.event.type).toBe('conversation.item.added');
});

it('odpověď nad strop relaci ukončí a další povel už neodejde', async () => {
  const { problems, server } = await recorded(undefined, { ...limits, responses: 2 });

  expect(problems[0]).toBe('Krok tool-result: překročen strop 2 odpovědí');
  expect(server.commands.filter((command) => command.type === 'response.create')).toHaveLength(3);
});

it('nečekaná chyba serveru nahrávání ukončí hned a v hlášení je jen její kód', async () => {
  const { problems, lines } = await recorded((command, reply) => {
    if (command.type !== 'session.update') return false;
    reply('error', { error: { code: 'invalid_value', message: 'Organizace Tajná', event_id: command.event_id } });
    return true;
  });

  expect(problems[0]).toBe('Krok configure: nečekaná chyba serveru (invalid_value)');
  expect(lines.at(-1)?.event.type).toBe('error');
});

it('chybějící povinný případ běh shodí, nepovinný jen vypíše', async () => {
  const { problems, output } = await recorded((command, reply) => {
    if (command.type === 'response.create' && command.response.max_output_tokens) {
      reply('response.created', { response: { id: 'resp_cut' } });
      reply('response.done', { response: { id: 'resp_cut', status: 'incomplete', output: [] } });
      return true;
    }
    if (command.type !== 'response.cancel' || !command.response_id) return false;
    reply('response.done', { response: { id: command.response_id, status: 'completed', output: [] } });
    return true;
  });

  expect(output).toContain('NE   neplatné argumenty nástroje (nepovinné)');
  expect(problems).toEqual(['Chybí: zrušená odpověď']);
});

it('odmítnuté spojení skončí stavem bez těla odpovědi', async () => {
  const server = createServer().on('upgrade', (_request, socket) => {
    socket.end('HTTP/1.1 401 Unauthorized\r\nContent-Length: 6\r\n\r\nTajné');
  }).listen(0, '127.0.0.1');
  await once(server, 'listening');
  const directory = mkdtempSync(join(tmpdir(), 'realtime-'));
  cleanup.push(() => server.close(), () => rmSync(directory, { recursive: true }));

  const { port } = server.address() as { port: number };
  const problems = await record(`ws://127.0.0.1:${port}`, KEY, join(directory, 'events.jsonl'), () => {});

  expect(problems[0]).toBe('Krok configure: spojení odmítnuto (HTTP 401)');
});
