import { existsSync, mkdirSync, mkdtempSync, readdirSync, rmSync, utimesSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, beforeEach, expect, it, vi, type MockInstance } from 'vitest';
import { expireRecordings } from './retention.ts';

const hour = 60 * 60_000;
const day = 24 * hour;
const start = Date.UTC(2026, 11, 26);
let directory: string;
let output: MockInstance<typeof console.log>;
let stop = () => {};

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval', 'Date'], now: start });
  directory = mkdtempSync(join(tmpdir(), 'retention-'));
  output = vi.spyOn(console, 'log').mockImplementation(() => {});
});
afterEach(() => {
  stop();
  vi.useRealTimers();
  vi.restoreAllMocks();
  rmSync(directory, { recursive: true, force: true });
});

const track = (digit: string, side = 'in') => `${digit.repeat(8)}-0000-4000-8000-000000000000-${side}.pcm`;
function aged(name: string, age: number) {
  writeFileSync(join(directory, name), 'x');
  const time = new Date(start - age);
  utimesSync(join(directory, name), time, time);
}
const files = () => readdirSync(directory).sort();

it('při startu smaže obě stopy starší než 7 dní, mladší a cizí soubory nechá', async () => {
  aged(track('1'), 7 * day + 1000);
  aged(track('1', 'out'), 7 * day + 1000);
  aged(track('2'), 7 * day - 1000);
  aged('poznamky.txt', 30 * day);
  aged('kopie-' + track('3'), 30 * day);
  stop = expireRecordings(directory);
  await vi.waitFor(() => expect(files()).toEqual([track('2'), 'kopie-' + track('3'), 'poznamky.txt'].sort()));
  expect(output).not.toHaveBeenCalled();
});

it('za běhu smaže nahrávku průběžně po uplynutí lhůty', async () => {
  aged(track('1'), 0);
  aged(track('2'), 8 * day);
  stop = expireRecordings(directory);
  await vi.waitFor(() => expect(files()).toEqual([track('1')]));
  // `waitFor` falešný čas po troškách posouvá, proto rezerva hodiny.
  vi.advanceTimersByTime(7 * day - hour);
  await new Promise((resolve) => setTimeout(resolve, 50));
  expect(files()).toEqual([track('1')]);
  vi.advanceTimersByTime(2 * hour);
  await vi.waitFor(() => expect(files()).toEqual([]));
});

it('chybějící složka nevadí, nesmazatelný soubor se zapíše a úklid pokračuje', async () => {
  // Složka se jménem stopy: unlink ji odmítne.
  mkdirSync(join(directory, track('1')));
  utimesSync(join(directory, track('1')), new Date(0), new Date(0));
  aged(track('2'), 8 * day);
  stop = expireRecordings(directory);
  await vi.waitFor(() => expect(files()).toEqual([track('1')]));
  expect(output.mock.calls.map(([line]) => JSON.parse(line))).toEqual([
    expect.objectContaining({ level: 'error', event: 'call_recording_cleanup_failed' }),
  ]);
  output.mockClear();
  stop();
  rmSync(directory, { recursive: true });
  stop = expireRecordings(directory);
  await new Promise((resolve) => setTimeout(resolve, 50));
  expect(existsSync(directory)).toBe(false);
  expect(output).not.toHaveBeenCalled();
});

it('nečitelnou složku jen zapíše', async () => {
  const file = join(directory, 'soubor');
  writeFileSync(file, 'x');
  stop = expireRecordings(file);
  await vi.waitFor(() => expect(output).toHaveBeenCalledTimes(1));
  expect(output.mock.calls[0]![0]).toContain('call_recording_cleanup_failed');
});
