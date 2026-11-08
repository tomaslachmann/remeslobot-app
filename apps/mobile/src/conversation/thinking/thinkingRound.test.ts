import { expect, it, vi } from 'vitest';
import { motion } from '@/ui/theme';
import { advanced, answerRecorded, answerStarted, nextChangeAt, noThinking, sentenceSeen, thoughtHeard, turnFailed, turnWorking, type ThinkingState } from './thinkingRound';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);

const { appearAfter, firstWordAfter, settle, word } = motion.thinking;
const SILENCE = 30_000;
const T0 = 10_000;
const THOUGHT = 'Mrknu do kalendáře.';
/** Poslední slovo myšlenky, která přijde v čase `at` u kola viditelného od začátku. */
const lastWordOf = (at: number) => at + 2 * word.step;

const tick = (state: ThinkingState, at: number) => advanced(state, at, SILENCE);
const waiting = () => sentenceSeen(noThinking, 5, T0);

it('koule se ukáže až po 0,4 s od věty řemeslníka', () => {
  const state = waiting();

  expect(state.round?.appeared).toBe(false);
  expect(nextChangeAt(state, SILENCE)).toBe(T0 + appearAfter);
  expect(tick(state, T0 + appearAfter - 1).round?.appeared).toBe(false);
  expect(tick(state, T0 + appearAfter).round?.appeared).toBe(true);
});

it('odpověď bez přemýšlení kouli rovnou uklidí a nezůstane po ní nic', () => {
  expect(answerStarted(waiting(), 'turn-1', T0 + 100)).toEqual(noThinking);
});

it('koule bez jediného znamení zmizí po tichu', () => {
  expect(tick(waiting(), T0 + SILENCE).round).toBeNull();
});

it('volání nástroje ticho odkládá', () => {
  const state = turnWorking(waiting(), 'turn-1', T0 + 20_000);

  expect(tick(state, T0 + SILENCE).round).not.toBeNull();
});

it('první slovo jde po půl vteřině od objevení, další myšlenka za předchozí na vlastním řádku', () => {
  const first = thoughtHeard(waiting(), 'turn-1', THOUGHT, T0 + 50, true);
  const second = thoughtHeard(first, 'turn-1', 'Máš volno.', T0 + 60, true);
  const words = second.round?.words ?? [];

  expect(words[0]?.at).toBe(T0 + appearAfter + firstWordAfter);
  expect(words[3]?.at).toBe((words[2]?.at ?? 0) + word.step + word.afterSentence);
  expect(words.map(({ line }) => line)).toEqual([0, 0, 0, 1, 1]);
  expect(second.round?.text).toBe(`${THOUGHT}\n\nMáš volno.`);
});

it('přemýšlení se bez odpovědi nesbalí, i když slova doběhla', () => {
  const state = thoughtHeard(waiting(), 'turn-1', THOUGHT, T0 + 1_000, true);

  expect(tick(state, T0 + 20_000).round?.turnId).toBe('turn-1');
});

it('s odpovědí se sbalí 1,5 s po posledním slově a zůstane čas od věty po myšlenku', () => {
  const heard = T0 + 2_000;
  const state = answerStarted(thoughtHeard(waiting(), 'turn-1', THOUGHT, heard, true), 'turn-1', heard + 100);
  const release = lastWordOf(heard) + settle;

  expect(nextChangeAt(tick(state, heard + 100), SILENCE)).toBe(release);
  expect(tick(state, release - 1).round).not.toBeNull();
  expect(tick(state, release)).toEqual({ round: null, finished: new Map([['turn-1', { text: THOUGHT, durationMs: 2_000 }]]) });
});

it('když odpověď přijde až po doběhnutí, sbalí se hned', () => {
  const heard = T0 + 2_000;
  const played = tick(thoughtHeard(waiting(), 'turn-1', THOUGHT, heard, true), heard + 10_000);
  const answered = answerStarted(played, 'turn-1', heard + 10_000);

  expect(tick(answered, heard + 10_000).round).toBeNull();
});

it('další myšlenka po odpovědi znamená, že tah běží: znovu čeká na odpověď', () => {
  const answered = answerStarted(thoughtHeard(noThinking, 'turn-1', THOUGHT, T0, true), 'turn-1', T0);

  expect(thoughtHeard(answered, 'turn-1', 'Ještě jedna.', T0 + 100, true).round?.answerAt).toBeNull();
});

it('myšlenka jiného tahu předchozí kolo ukončí a to zůstane sbalené', () => {
  const next = thoughtHeard(thoughtHeard(noThinking, 'turn-1', THOUGHT, T0, true), 'turn-2', 'Další.', T0 + 500, true);

  expect(next.round?.turnId).toBe('turn-2');
  expect([...next.finished.keys()]).toEqual(['turn-1']);
});

it('odpověď jiného tahu běžící kolo neukončí', () => {
  const state = thoughtHeard(noThinking, 'turn-1', THOUGHT, T0, true);

  expect(answerStarted(state, 'turn-2', T0 + 10).round?.answerAt).toBeNull();
});

it('chyba tahu přemýšlení zahodí, i uprostřed přehrávání', () => {
  expect(turnFailed(thoughtHeard(waiting(), 'turn-1', THOUGHT, T0 + 500, true), 'turn-1')).toEqual(noThinking);
});

it('zmlklý tah s textem se po tichu sbalí, nezůstane navždy', () => {
  const state = tick(thoughtHeard(noThinking, 'turn-1', THOUGHT, T0, true), T0 + SILENCE);

  expect(state.round).toBeNull();
  expect(state.finished.has('turn-1')).toBe(true);
});

it('záznam odpovědi na starší větu čekání na novou nekončí, novější ano', () => {
  expect(answerRecorded(waiting(), 'turn-0', 4, T0).round).not.toBeNull();
  expect(answerRecorded(waiting(), 'turn-1', 6, T0).round).toBeNull();
});

it('s „Omezit pohyb“ slova neběží a sbalí se 1,5 s po příchodu', () => {
  const state = answerStarted(thoughtHeard(noThinking, 'turn-1', THOUGHT, T0, false), 'turn-1', T0);

  expect(state.round?.words.map(({ at }) => at)).toEqual([T0, T0, T0]);
  expect(tick(state, T0 + settle).round).toBeNull();
});
