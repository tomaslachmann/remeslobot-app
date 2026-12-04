import { expect, it, vi } from 'vitest';
import { motion } from '@/ui/theme';
import { advanced, answerRecorded, answerRetracted, answerStarted, nextChangeAt, noThinking, sentenceSeen, thoughtHeard, turnFailed, turnWorking, type ThinkingRound, type ThinkingState } from './thinkingRound';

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
  expect(answerStarted(waiting(), 'turn-1', T0 + 100)).toMatchObject({ round: null, finished: new Map() });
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
  expect(tick(state, release)).toMatchObject({ round: null, finished: new Map([['turn-1', { text: THOUGHT, durationMs: 2_000, startedAt: T0 }]]) });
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
  expect(turnFailed(thoughtHeard(waiting(), 'turn-1', THOUGHT, T0 + 500, true), 'turn-1')).toMatchObject({ round: null, finished: new Map() });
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

it('věta, pro kterou kolo běželo, po tichu nové kolo nespustí; novější ano', () => {
  const silent = tick(waiting(), T0 + SILENCE);

  expect(sentenceSeen(silent, 5, T0 + SILENCE).round).toBeNull();
  expect(sentenceSeen(silent, 6, T0 + SILENCE).round?.sentenceSeq).toBe(6);
});

it('věta během běžícího kola nic nepřeruší a počká na jeho konec', () => {
  const playing = thoughtHeard(waiting(), 'turn-1', THOUGHT, T0, true);
  const during = sentenceSeen(playing, 6, T0 + 100);

  expect(during).toBe(playing);
  expect(sentenceSeen({ ...during, round: null }, 6, T0 + 200).round?.sentenceSeq).toBe(6);
});

it('kolo, které začala myšlenka, si větu vezme za svou a po jeho konci se koule nevrátí', () => {
  const adopted = sentenceSeen(thoughtHeard(noThinking, 'turn-1', THOUGHT, T0, true), 5, T0 + 100);

  expect(adopted.round?.sentenceSeq).toBe(5);
  expect(sentenceSeen({ ...adopted, round: null }, 5, T0 + 200).round).toBeNull();
});

it('myšlenka bez jediného slova se ignoruje: koule nevisí a odpověď není schovaná', () => {
  const empty = thoughtHeard(waiting(), 'turn-1', '**', T0 + 100, true);

  expect(empty.round).toMatchObject({ thoughtAt: null, turnId: null, heardAt: T0 + 100 });
  expect(answerStarted(empty, 'turn-1', T0 + 200).round).toBeNull();
});

it('kolo bez slov se s odpovědí sbalí hned a čas další změny je vždy číslo', () => {
  const round = { ...thoughtHeard(noThinking, 'turn-1', THOUGHT, T0, true).round, words: [], answerAt: T0 + 100 } as ThinkingRound;
  const state = { ...noThinking, round };

  expect(nextChangeAt(state, SILENCE)).toBe(T0 + 100);
  expect(tick(state, T0 + 100).round).toBeNull();
});

it('tah, který po tichu pokračuje, naváže na svůj text a začátek', () => {
  const first = tick(thoughtHeard(waiting(), 'turn-1', THOUGHT, T0 + 1_000, true), T0 + 1_000 + SILENCE);
  const later = T0 + 40_000;
  const resumed = thoughtHeard(first, 'turn-1', 'Máš volno.', later, true);

  expect(resumed.round).toMatchObject({ startedAt: T0, text: `${THOUGHT}\n\nMáš volno.` });

  const done = tick(answerStarted(resumed, 'turn-1', later), later + 60_000);
  expect(done.finished.get('turn-1')).toMatchObject({ text: `${THOUGHT}\n\nMáš volno.`, durationMs: 40_000 });
});

it('kolo z dřívější myšlenky si novou větu nevezme a po konci kola koule přijde', () => {
  const earlier = thoughtHeard(noThinking, 'turn-1', THOUGHT, T0, true);
  const during = sentenceSeen(earlier, 7, T0 + 5_000);

  expect(during).toBe(earlier);
  expect(sentenceSeen({ ...during, round: null }, 7, T0 + 6_000).round?.sentenceSeq).toBe(7);
});

it('stažená odpověď vrátí skončené kolo jako kouli tahu, po 0,4 s; opravená odpověď ji zase uklidí', () => {
  const answered = answerStarted(waiting(), 'turn-1', T0 + 100);
  const retracted = answerRetracted(answered, 'turn-1', T0 + 2_000);

  expect(retracted.round).toMatchObject({ turnId: 'turn-1', appeared: false, answerAt: null });
  expect(tick(retracted, T0 + 2_000 + appearAfter).round?.appeared).toBe(true);
  expect(answerStarted(retracted, 'turn-1', T0 + 3_000).round).toBeNull();
});

it('stažená odpověď v kole, které ještě doběhá, ho nesbalí: čeká na opravenou', () => {
  const answered = answerStarted(thoughtHeard(waiting(), 'turn-1', THOUGHT, T0 + 1_000, true), 'turn-1', T0 + 1_500);
  const retracted = answerRetracted(answered, 'turn-1', T0 + 1_600);

  expect(retracted.round).toMatchObject({ turnId: 'turn-1', text: THOUGHT, answerAt: null });
  expect(tick(retracted, lastWordOf(T0 + 1_000) + settle + 1_000).round).not.toBeNull();
});

it('stažená odpověď jiného tahu běžící kolo nemění', () => {
  const playing = thoughtHeard(waiting(), 'turn-2', THOUGHT, T0 + 1_000, true);

  expect(answerRetracted(playing, 'turn-1', T0 + 1_500)).toBe(playing);
});
