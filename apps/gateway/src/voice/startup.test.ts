import { spawn, spawnSync } from 'node:child_process';
import { generateKeyPairSync } from 'node:crypto';
import { once } from 'node:events';
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { createServer, type AddressInfo } from 'node:net';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, it, vi } from 'vitest';
import { voiceModule } from './app/modules.ts';
import { callJournal } from './calls/journal.ts';

const voice = fileURLToPath(new URL('.', import.meta.url));

const pkcs8 = { type: 'pkcs8', format: 'pem' } as const;
// Klíče vznikají jen pro test, žádný skutečný v repu není.
const rsaKey = generateKeyPairSync('rsa', { modulusLength: 2048 }).privateKey.export(pkcs8);
const ecKey = generateKeyPairSync('ec', { namedCurve: 'prime256v1' }).privateKey.export(pkcs8);
const account = { project_id: 'projekt', client_email: 'tajna-data-uctu@example.test', private_key: rsaKey };

/** Prostředí platné služby; účet je soubor, který po testu zmizí. */
function environment(dir: string, content: string) {
  const path = join(dir, 'soukromy-ucet.json');
  writeFileSync(path, content);

  return {
    PORT: '8084', VOICE_SAMPLE_RATE: '24000', API_URL: 'http://api.test/api',
    VOICE_MODEL: 'model', VOICE_SYNTHESIZER: 'gemini', VOICE_SPEND_SECRET: 's'.repeat(48),
    VOICE_STYLE: 'test', VOICE_REGION: 'eu', GOOGLE_APPLICATION_CREDENTIALS: path,
  };
}

const withAccount = (change: object) => JSON.stringify({ ...account, ...change });
const valid = withAccount({});

it.each([
  { case: 'prázdná frekvence', name: 'VOICE_SAMPLE_RATE', value: '   ' },
  { case: 'port mimo rozsah', name: 'PORT', value: '0' },
  { case: 'vadná adresa API', name: 'API_URL', value: 'vadná-adresa' },
  { case: 'chybějící tajemství', name: 'VOICE_SPEND_SECRET', value: '' },
  { case: 'chybějící syntéza', name: 'VOICE_SYNTHESIZER', value: '' },
  { case: 'neznámá syntéza', name: 'VOICE_SYNTHESIZER', value: 'gemni' },
  { case: 'styl z mezer', name: 'VOICE_STYLE', value: '   ' },
  { case: 'region zděděný z objektu', name: 'VOICE_REGION', value: 'constructor' },
  { case: 'chybějící cesta k účtu', name: 'GOOGLE_APPLICATION_CREDENTIALS', value: '' },
  { case: 'účet není JSON', name: 'GOOGLE_APPLICATION_CREDENTIALS', content: 'tajna-data-uctu' },
  { case: 'účet bez projektu', name: 'GOOGLE_APPLICATION_CREDENTIALS', content: withAccount({ project_id: '' }) },
  { case: 'účet s e-mailem z mezer', name: 'GOOGLE_APPLICATION_CREDENTIALS', content: withAccount({ client_email: '  ' }) },
  { case: 'účet bez klíče', name: 'GOOGLE_APPLICATION_CREDENTIALS', content: withAccount({ private_key: undefined }) },
  { case: 'poškozený klíč', name: 'GOOGLE_APPLICATION_CREDENTIALS', content: withAccount({ private_key: 'tajna-data-uctu' }) },
  { case: 'klíč jiného typu než RSA', name: 'GOOGLE_APPLICATION_CREDENTIALS', content: withAccount({ private_key: ecKey }) },
])('$case: start skončí chybou se jménem $name', ({ name, value, content = valid }) => {
  const dir = mkdtempSync(join(tmpdir(), 'voice-'));
  try {
    const env = environment(dir, content);
    const result = spawnSync(process.execPath, ['--import', 'tsx', 'main.ts'], {
      cwd: voice, timeout: 10_000, encoding: 'utf8',
      env: value === undefined ? env : { ...env, [name]: value },
    });

    expect(result.status).toBe(1);
    // Jen řádek chyby: výpis pádu ukazuje i zdrojový kód a jméno by se v něm našlo samo.
    expect(result.stderr).toMatch(new RegExp(`^Error: .*${name}`, 'm'));
    expect(result.stdout + result.stderr).not.toMatch(/tajna-data-uctu|soukromy-ucet|PRIVATE KEY|voice_listening/);
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
}, 15_000);

it('s platným nastavením vstupní bod začne naslouchat', async () => {
  const dir = mkdtempSync(join(tmpdir(), 'voice-'));
  // Volný port přidělí systém; vstupní bod nulu nepřijímá.
  const probe = createServer().listen(0);
  await once(probe, 'listening');
  const { port } = probe.address() as AddressInfo;
  probe.close();
  await once(probe, 'close');
  const child = spawn(process.execPath, ['--import', 'tsx', 'main.ts'], {
    cwd: voice, timeout: 10_000, env: { ...environment(dir, valid), PORT: String(port) },
  });
  const closed = once(child, 'close');
  try {
    let errors = '';
    child.stderr.on('data', (chunk) => { errors += String(chunk); });
    const first = await Promise.race([
      once(child.stdout, 'data').then(([chunk]) => String(chunk)),
      closed.then(() => errors),
    ]);

    expect(JSON.parse(first)).toEqual({ level: 'info', event: 'voice_listening', port });
    expect((await fetch(`http://127.0.0.1:${port}/health`)).status).toBe(200);
  } finally {
    child.kill();
    await closed;
    rmSync(dir, { recursive: true, force: true });
  }
}, 15_000);

it('registr spustí jen zvolený modul a neznámou variantu odmítne', () => {
  const other = vi.fn(() => 'jiný');
  const modules = { first: () => 'první', other };
  expect(voiceModule('VOICE_SYNTHESIZER', 'first', modules)).toBe('první');
  expect(() => voiceModule('VOICE_SYNTHESIZER', 'constructor', modules)).toThrow('Neznámý modul');
  expect(other).not.toHaveBeenCalled();
});

it('deník hovoru spojí události bez čísla a obsahu přepisu', () => {
  const output = vi.spyOn(console, 'log').mockImplementation(() => {});
  try {
    const call = callJournal('+420 777 123 456');
    call.transcript();
    call.end();
    callJournal(null).end();

    const lines = output.mock.calls.map(([line]) => JSON.parse(String(line)));
    const id = lines[0].journalId;
    expect(id).toEqual(expect.any(String));
    expect(lines.slice(0, 3)).toEqual([
      { level: 'info', event: 'call_started', journalId: id, caller: '***' },
      { level: 'info', event: 'call_transcript_redacted', journalId: id },
      { level: 'info', event: 'call_ended', journalId: id },
    ]);
    expect(lines[3].journalId).not.toBe(id);
    expect(lines[3].caller).toBe('withheld');
  } finally {
    output.mockRestore();
  }
});
