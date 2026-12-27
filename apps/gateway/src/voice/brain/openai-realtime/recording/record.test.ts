import { once } from 'node:events';
import { mkdtempSync, readdirSync, readFileSync, rmSync } from 'node:fs';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, expect, it, vi } from 'vitest';
import { limits, record } from './record.ts';
import type { RecordedLine } from './session.ts';
import { realtimeServer } from './testing/realtime-server.ts';

const KEY = 'tajny-klic-123';
const cleanup: (() => void)[] = [];

afterEach(() => cleanup.splice(0).forEach((clean) => clean()));

/** Jediná pojistka útraty: server musí vidět konec spojení, ne jen klient přestat číst. */
const disconnected = (server: { open(): number }) => vi.waitFor(() => expect(server.open()).toBe(0));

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
  await disconnected(server);
  expect(output).not.toContain('NE ');
  // Všechno, co posíláme sami, je mezi povolenými poli.
  expect(lines.filter((line) => line.dir === 'out' && JSON.stringify(line).includes('odstraněno'))).toEqual([]);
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
  for (const secret of [KEY, 'sess_tajna', 'conv_tajna', 'ek_tajny']) expect(text + output).not.toContain(secret);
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
  const { problems, lines, server } = await recorded((command) => command.type === 'response.create', { ...limits, durationMs: 300 });

  expect(problems[0]).toBe('Krok text-answer: překročen strop 300 ms');
  await disconnected(server);
  expect(lines.at(-1)?.event.type).toBe('conversation.item.added');
});

it('odpověď nad strop relaci ukončí a další povel už neodejde', async () => {
  const { problems, server } = await recorded(undefined, { ...limits, responses: 2 });

  expect(problems[0]).toBe('Krok tool-result: překročen strop 2 odpovědí');
  await disconnected(server);
  expect(server.commands.filter((command) => command.type === 'response.create')).toHaveLength(3);
});

it('nečekaná chyba serveru nahrávání ukončí hned a v hlášení je jen její kód', async () => {
  const { problems, lines, server } = await recorded((command, reply) => {
    if (command.type !== 'session.update') return false;
    reply('error', { error: { code: 'invalid_value', message: 'Organizace Tajná', event_id: command.event_id } });
    // Co už bylo na cestě, do nahrávky ani dál nejde.
    reply('session.updated', { session: command.session });
    return true;
  });

  expect(problems[0]).toBe('Krok configure: chyba serveru (invalid_value)');
  await disconnected(server);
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

it('selhané spojení ohlásí jen kód chyby', async () => {
  const server = await realtimeServer();
  server.close();
  const directory = mkdtempSync(join(tmpdir(), 'realtime-'));
  cleanup.push(() => rmSync(directory, { recursive: true }));

  const problems = await record(server.url, KEY, join(directory, 'events.jsonl'), () => {});

  expect(problems[0]).toBe('Krok configure: spojení selhalo (ECONNREFUSED)');
});

const SECRET = `org-Tajna ${KEY}`;

it.each([
  ['text, který není JSON', `<html>${SECRET}</html>`],
  ['binární rámec', Buffer.from(JSON.stringify({ type: 'x', message: SECRET }))],
  ['událost bez typu', JSON.stringify({ message: SECRET })],
  ['null', 'null'],
  ['událost, na které spadne porovnání', JSON.stringify({ type: 'response.done', message: SECRET })],
])('%s relaci ukončí bez výpisu obsahu a nahrávka zůstane', async (_name, message) => {
  const printed = [vi.spyOn(process.stdout, 'write'), vi.spyOn(process.stderr, 'write')];
  const { problems, output, lines, server } = await recorded((command, reply, raw) => {
    if (command.type !== 'response.create') return false;
    reply('response.created', { response: { id: 'resp_1' } });
    // Až když scénář čeká na konec odpovědi.
    setTimeout(() => raw(message), 20);
    return true;
  });

  expect(problems[0]).toBe('Krok text-answer: neplatná zpráva');
  expect(problems.join() + output + printed.flatMap((spy) => spy.mock.calls).join()).not.toMatch(/Tajna|tajny-klic/);
  expect(lines.some((line) => line.event.type === 'response.created')).toBe(true);
  await disconnected(server);
  vi.restoreAllMocks();
});

it('událost v nečekaném tvaru, na které spadne scénář, se ohlásí bez obsahu', async () => {
  const { problems } = await recorded((command, reply) => {
    if (command.response?.tool_choice?.name !== 'free_slots') return false;
    reply('response.created', { response: { id: 'resp_x' } });
    reply('response.done', { response: { id: 'resp_x', output: SECRET } });
    return true;
  });

  expect(problems[0]).toBe('Událost má nečekaný tvar');
});

it.each([
  ['neznámý kód', { code: SECRET, type: 'jiny' }, 'neznámá chyba serveru'],
  ['neznámý kód známého druhu', { code: SECRET, type: 'server_error' }, 'chyba serveru (server_error)'],
  ['chyba bez podrobností', undefined, 'neznámá chyba serveru'],
])('%s se do hlášení nedostane', async (_name, error, expected) => {
  const { problems } = await recorded((command, reply) => {
    if (command.type === 'session.update') reply('error', { error });
    return true;
  });

  expect(problems[0]).toBe(`Krok configure: ${expected}`);
});

it.each([[undefined], ['inf'], [4096]])('bez přijatého stropu tokenů (%s) žádná odpověď nevznikne', async (accepted) => {
  const { problems, server } = await recorded((command, reply) => {
    if (command.type !== 'session.update') return false;
    reply('session.updated', { session: { ...command.session, max_output_tokens: accepted } });
    return true;
  });

  expect(problems[0]).toBe('Krok configure: server nepřijal strop výstupních tokenů');
  expect(server.commands.map((command) => command.type)).toEqual(['session.update']);
  await disconnected(server);
});

it('když po čištění zbude něco podobného klíči, soubor nevznikne a obsah se nevypíše', async () => {
  const server = await realtimeServer((command, reply) => {
    if (command.type === 'session.update') reply('error', { error: { message: 'x_sk-Tajne' } });
    return true;
  });
  const directory = mkdtempSync(join(tmpdir(), 'realtime-'));
  cleanup.push(server.close, () => rmSync(directory, { recursive: true }));
  const output: string[] = [];

  const problems = await record(server.url, KEY, join(directory, 'events.jsonl'), (line) => output.push(line));

  expect(readdirSync(directory)).toEqual([]);
  expect(problems.at(-1)).toBe('V nahrávce zůstalo něco podobného klíči, soubor se nezapsal (krok configure, řádek 3)');
  expect(problems.join() + output.join()).not.toContain('Tajne');
});

it('české slovo na -ek se spojovníkem nahrávku nezahodí', async () => {
  const { problems, text } = await recorded((command, reply) => {
    if (command.type === 'conversation.item.create') reply('conversation.item.done', { item: { content: [{ text: 'balíček- na zítřek-pozítří' }] } });
    return false;
  });

  expect(problems).toEqual([]);
  expect(text).toContain('balíček- na zítřek-pozítří');
});
