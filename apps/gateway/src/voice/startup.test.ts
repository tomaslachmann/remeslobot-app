import { spawnSync } from 'node:child_process';
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, it, vi } from 'vitest';
import { voiceModule } from './app/modules.ts';
import { callJournal } from './calls/journal.ts';

const voice = fileURLToPath(new URL('.', import.meta.url));

it.each([
  ['VOICE_SAMPLE_RATE', '   '],
  ['PORT', '70000'],
  ['API_URL', 'vadná-adresa'],
  ['VOICE_SPEND_SECRET', ''],
  ['GOOGLE_APPLICATION_CREDENTIALS', ''],
  ['GOOGLE_APPLICATION_CREDENTIALS', 'vadný soubor'],
] as const)('chyba %s zastaví skutečný vstupní bod před nasloucháním', (name, value) => {
  const dir = mkdtempSync(join(tmpdir(), 'voice-'));
  try {
    const path = join(dir, 'soukromy-ucet.json');
    writeFileSync(path, 'tajna-data-uctu');
    const result = spawnSync(process.execPath, ['--import', 'tsx', 'main.ts'], {
      cwd: voice, timeout: 4000, encoding: 'utf8',
      env: {
        PORT: '8084', VOICE_SAMPLE_RATE: '24000', API_URL: 'http://api.test/api',
        VOICE_MODEL: 'model', VOICE_SYNTHESIZER: 'gemini', VOICE_SPEND_SECRET: 's'.repeat(48),
        VOICE_STYLE: 'test', VOICE_REGION: 'eu', GOOGLE_APPLICATION_CREDENTIALS: path,
        [name]: value === 'vadný soubor' ? path : value,
      },
    });

    expect(result.status).toBe(1);
    expect(result.stderr).toContain(name);
    expect(result.stdout + result.stderr).not.toMatch(/tajna-data-uctu|soukromy-ucet|voice_listening/);
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
});

it('registr spustí jen zvolený modul a neznámou variantu odmítne', () => {
  const other = vi.fn(() => 'jiný');
  const modules = { first: () => 'první', other };
  expect(voiceModule('speech', 'first', modules)).toBe('první');
  expect(() => voiceModule('speech', 'constructor', modules)).toThrow('Neznámý modul');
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
