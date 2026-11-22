import { onlineManager } from '@tanstack/react-query';
import { afterEach, expect, it, vi } from 'vitest';
import { networkFailure } from '@/api/rejection';
import { fullPageEndingWith, key, openedWith, page, roomHistory } from '@/testSupport/roomHistory';
import { setUpRoomScreen } from '@/testSupport/roomScreen';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

/*
 * Zúžení historie na zakázku (#559) přes šev hooku: výpadek během čtení nového zúžení vrátí, co bylo
 * vidět naposledy, i se zápisy a vráceními, které mezitím proběhly. Návrat zobrazené zúžení obnoví
 * z cache a načte znovu (další čekající čtení), to tu testy nechávají viset.
 */

setUpRoomScreen();
afterEach(() => onlineManager.setOnline(true));

const narrowing = () => openedWith(page('a', 'b'));

it('zpráva zapsaná během čtení filtru, které přeruší výpadek, se s vrácenou historií neztratí', async () => {
  const { run, ids, fail, state } = await narrowing();
  await run((history) => history.narrow('job'));
  await run((history) => history.write({ text: 'nova', channel: 'sms' }, key));

  await fail(networkFailure);

  expect(ids()).toEqual(['a', 'b', 'nova']);
  expect(state().jobId).toBeNull();
  expect(state().failure).toBe(networkFailure);
});

it('vrácení hasOlder platí i po přerušeném filtru', async () => {
  const { run, answer, fail, state } = await narrowing();
  await run((history) => history.load());
  await answer(fullPageEndingWith('a'));
  expect(state().hasOlder).toBe(true);

  await run((history) => history.narrow('job'));
  expect(state().hasOlder).toBe(false);
  await fail(networkFailure);

  expect(state().hasOlder).toBe(true);
});

it('výpadek staršího filtru nevrátí historii, když řemeslník mezitím zvolil jiný', async () => {
  const { run, ids, reads, state, answer } = await narrowing();
  await run((history) => history.narrow('job-1'));
  await run((history) => history.narrow('job-2'));

  await run(() => reads[0]?.reject(networkFailure));
  expect(state()).toMatchObject({ jobId: 'job-2', messages: null, loading: true, failure: null });

  await run(() => reads[1]?.resolve(page('c')));
  expect(ids()).toEqual(['c']);
  expect(state().jobId).toBe('job-2');
  await answer([]);
});

it('výpadek po dvou filtrech vrátí poslední zobrazené zprávy i jejich zúžení, ne jen to z prvního ťuknutí', async () => {
  const { run, ids, reads, state } = await narrowing();
  await run((history) => history.narrow('job-1'));
  await run((history) => history.narrow('job-2'));

  await run(() => reads[1]?.reject(networkFailure));
  await run(() => reads[0]?.reject(networkFailure));

  expect(state()).toMatchObject({ jobId: null, failure: networkFailure });
  expect(ids()).toEqual(['a', 'b']);
});

it('druhé ťuknutí bez signálu, když první čtení visí: vrátí se poslední zobrazené a pozdní odpověď se zahodí', async () => {
  const { run, ids, reads, state, setOnline } = await narrowing();
  await run((history) => history.narrow('job-1'));
  await setOnline(false);

  await run((history) => history.narrow('job-2'));

  expect(state()).toMatchObject({ jobId: null, failure: null });
  expect(ids()).toEqual(['a', 'b']);
  expect(reads.map(({ query }) => query.jobId)).not.toContain('job-2');

  await run(() => reads[0]?.resolve(page('c')));
  expect(ids()).toEqual(['a', 'b']);
  expect(state().jobId).toBeNull();
});

it('signál přišel během čtení filtru a obnova po něm spadla: vrátí se poslední zobrazené', async () => {
  const { run, ids, fail, state, setOnline } = await narrowing();
  await run((history) => history.narrow('job'));
  await setOnline(false);
  await setOnline(true);

  await fail(networkFailure);
  expect(state()).toMatchObject({ jobId: 'job', messages: null, loading: true });

  await fail(networkFailure);

  expect(state()).toMatchObject({ jobId: null, failure: networkFailure });
  expect(ids()).toEqual(['a', 'b']);
});

it('po úspěšném čtení se starší stav zapomene: další výpadek vrací to, co bylo vidět naposledy', async () => {
  const { run, ids, answer, fail, state } = await narrowing();
  await run((history) => history.narrow('job-1'));
  await answer(page('c'));

  await run((history) => history.narrow('job-2'));
  await fail(networkFailure);

  expect(state().jobId).toBe('job-1');
  expect(ids()).toEqual(['c']);
});

it('bez signálu po úspěšném čtení není co vracet: zobrazené zůstává', async () => {
  const { run, ids, answer, state, setOnline } = await narrowing();
  await run((history) => history.narrow('job-1'));
  await answer(page('c'));
  await setOnline(false);

  await run((history) => history.narrow('job-2'));

  expect(state().jobId).toBe('job-1');
  expect(ids()).toEqual(['c']);
});

it('zpráva zapsaná mezi dvěma čteními se při návratu k poslednímu stavu neztratí', async () => {
  const { run, ids, reads } = await narrowing();
  await run((history) => history.narrow('job-1'));
  await run((history) => history.write({ text: 'nova', channel: 'sms' }, key));
  await run((history) => history.narrow('job-2'));

  await run(() => reads[1]?.reject(networkFailure));
  await run(() => reads[0]?.reject(networkFailure));

  expect(ids()).toEqual(['a', 'b', 'nova']);
});

it('zpráva vrácená mezi dvěma čteními se při návratu k poslednímu stavu neobjeví', async () => {
  const { run, ids, reads } = await narrowing();
  await run((history) => history.narrow('job-1'));
  await run((history) => history.undo('a', key));
  await run((history) => history.narrow('job-2'));

  await run(() => reads[1]?.reject(networkFailure));
  await run(() => reads[0]?.reject(networkFailure));

  expect(ids()).toEqual(['b']);
});

it('výpadek filtru bez dat k vrácení zůstane chybou a „Zkusit znovu“ zkusí ten filtr znovu', async () => {
  const { fail, answer, run, state, reads, ids } = await roomHistory('job');

  await fail(networkFailure);
  expect(state()).toMatchObject({ jobId: 'job', messages: null, failure: networkFailure });

  await run((history) => history.retry());
  expect(reads[0]?.query).toEqual({ jobId: 'job' });
  await answer(page('c'));

  expect(ids()).toEqual(['c']);
});

it('bez signálu a bez zpráv k zachování filtr dál zkusí načíst a řekne proč ne', async () => {
  const { fail, run, state, reads, setOnline } = await roomHistory();
  await fail(networkFailure);
  await setOnline(false);

  await run((history) => history.narrow('job'));
  expect(reads[0]?.query).toEqual({ jobId: 'job' });
  await fail(networkFailure);

  expect(state()).toMatchObject({ jobId: 'job', messages: null, failure: networkFailure });
});
