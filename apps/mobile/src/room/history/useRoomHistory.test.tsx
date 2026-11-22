import { onlineManager } from '@tanstack/react-query';
import { afterEach, expect, it, vi } from 'vitest';
import { networkFailure } from '@/api/rejection';
import { fullPageEndingWith, key, openedWith, page, roomHistory, shown } from '@/testSupport/roomHistory';
import { setUpRoomScreen } from '@/testSupport/roomScreen';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

/*
 * Historie místnosti nad TanStack Query (#559): zápis a vrácení během čtení, dočítání starších,
 * obnovení a zúžení na zakázku. Souběhy, které obrazovka sama nevyvolá spolehlivě, jdou přes šev
 * hooku. Výpadek během čtení nového zúžení vrátí, co bylo vidět naposledy, i se zápisy a vráceními,
 * které mezitím proběhly. Vrácené zúžení se z cache ukáže a načte znovu (další čekající čtení).
 */

setUpRoomScreen();
afterEach(() => onlineManager.setOnline(true));

it('zpráva zapsaná během dočítání starších se neztratí', async () => {
  const { run, ids, answer, reads } = await openedWith(fullPageEndingWith('a'));

  await run((history) => history.older());
  await run((history) => history.write({ text: 'nova', channel: 'sms' }, key));
  expect(reads[0]?.query).toEqual({ jobId: null, beforeId: 'a' });
  await answer(page('stara'));

  expect(ids()?.[0]).toBe('stara');
  expect(ids()?.at(-1)).toBe('nova');
});

it('zpráva vrácená během dočítání starších se neobjeví znovu', async () => {
  const { run, ids, answer } = await openedWith(fullPageEndingWith('a'));

  await run((history) => history.older());
  await run((history) => history.undo('p3', key));
  await answer(page('stara'));

  expect(ids()).not.toContain('p3');
});

it('zpráva zapsaná během načítání zůstane a vrácená se neobjeví', async () => {
  const { run, ids, answer } = await openedWith(page('a', 'b'));

  await run((history) => history.load());
  await run((history) => history.write({ text: 'nova', channel: 'sms' }, key));
  await run((history) => history.undo('b', key));
  await answer(page('a', 'b'));

  expect(ids()).toEqual(['a', 'nova']);
});

it('nový pokus vrácený do „neznámý“ v historii zůstane se stavem z odpovědi', async () => {
  const { run, ids, state, undoing } = await openedWith(page('a', 'b'));
  undoing.status = 'unknown';

  const returned = await run((history) => history.undo('b', key));

  expect(returned.status).toBe('unknown');
  expect(ids()).toEqual(['a', 'b']);
  expect(state().messages?.map(({ status }) => status)).toEqual(['sent', 'unknown']);
});

it('nový pokus vrácený do „neznámý“ během načítání nepřepíše odpověď čtení, která ho ještě vede jako čekající', async () => {
  const { run, state, answer, undoing } = await openedWith(page('a', 'b'));
  undoing.status = 'unknown';

  await run((history) => history.load());
  await run((history) => history.undo('b', key));
  await answer([shown('a'), { ...shown('b'), status: 'queued', undo_until: '2026-11-04T15:01:00.000000Z' }]);

  expect(state().messages?.map(({ id, status, undo_until }) => [id, status, undo_until])).toEqual([
    ['a', 'sent', null],
    ['b', 'unknown', null],
  ]);
});

it('zapsaná zpráva, kterou odpověď čtení už má, se nezdvojí', async () => {
  const { run, ids, answer } = await openedWith(page('a'));

  await run((history) => history.load());
  await run((history) => history.write({ text: 'nova', channel: 'sms' }, key));
  await answer(page('a', 'nova'));

  expect(ids()).toEqual(['a', 'nova']);
});

it('opakované načtení nechá dočtené starší stránky a jejich hasOlder', async () => {
  const { run, ids, answer, state, reads } = await openedWith(fullPageEndingWith('a'));
  await run((history) => history.older());
  await answer(fullPageEndingWith('stara', 'o'));
  const count = ids()?.length;

  await run((history) => history.load());
  await answer(fullPageEndingWith('a'));
  expect(reads[0]?.query).toEqual({ jobId: null, beforeId: 'a' });
  await answer(fullPageEndingWith('stara', 'o'));

  expect(ids()?.length).toBe(count);
  expect(ids()?.[0]).toBe('stara');
  expect(state().hasOlder).toBe(true);
});

it('když je dočteno všechno, opakované načtení hasOlder nezapne', async () => {
  const { run, answer, state } = await openedWith(fullPageEndingWith('a'));
  await run((history) => history.older());
  await answer(page('stara'));
  expect(state().hasOlder).toBe(false);

  await run((history) => history.load());
  await answer(fullPageEndingWith('a'));
  await answer(page('stara'));

  expect(state().hasOlder).toBe(false);
});

it('když čerstvá stránka na známé zprávy nenavazuje, zůstane jen ona', async () => {
  const { run, ids, answer } = await openedWith(page('a', 'b'));

  await run((history) => history.load());
  await answer(page('x', 'y'));

  expect(ids()).toEqual(['x', 'y']);
});

it('dávno zapsaná zpráva, která v další odpovědi není, se na konec nepřipojí', async () => {
  const { run, ids, answer } = await openedWith(page('a', 'b'));
  await run((history) => history.write({ text: 'stara-zapsana', channel: 'sms' }, key));

  await run((history) => history.load());
  await answer(page('b', 'c'));

  expect(ids()).toEqual(['b', 'c']);
});

it('obnovení hlavičky nečte zprávy a nová nabídka kanálů je hned vidět', async () => {
  const { run, offer, reads, state } = await openedWith(page('a'));
  offer.channels = ['email'];

  await run((history) => history.refreshRoom());

  expect(reads).toHaveLength(0);
  expect(state().room?.channels).toEqual(['email']);
});

it('„Zkusit znovu“ obnovení hlavičky po úspěchu proužek nenechá viset', async () => {
  const { run, offer, state } = await openedWith(page('a'));
  offer.failure = networkFailure;

  await run((history) => history.refreshRoom());
  expect(state().failure).toBe(networkFailure);

  offer.failure = null;
  await run((history) => history.retry());

  expect(state().failure).toBeNull();
});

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

it('po návratu se starý stav zapomene: dočtené zprávy další ťuknutí bez signálu nesmaže', async () => {
  const { run, ids, answer, fail, setOnline } = await openedWith(fullPageEndingWith('a'));
  await run((history) => history.narrow('job'));
  await fail(networkFailure);
  await answer(fullPageEndingWith('a'));
  await run((history) => history.older());
  await answer(page('z'));
  await setOnline(false);

  await run((history) => history.narrow('job'));

  expect(ids()?.[0]).toBe('z');
});

it('dvojí ťuknutí na zúžení během jeho čtení pošle jedno čtení a spadlé dočtení zprávy nepřepíše', async () => {
  const { run, ids, answer, fail, reads, state } = await narrowing();
  await run((history) => history.narrow('job'));
  await run((history) => history.narrow('job'));
  expect(reads).toHaveLength(1);
  await answer(fullPageEndingWith('c'));

  await run((history) => history.older());
  await fail(networkFailure);

  expect(state().failure).toBe(networkFailure);
  expect(ids()?.[0]).toBe('c');
  expect(state().jobId).toBe('job');
});

it('vrácená zpráva se po novém otevření místnosti neobjeví v zúžení, kde se během čtení zapsala', async () => {
  const { run, ids, answer, reads, reopen } = await openedWith(page('a'), 'job-1');
  await run((history) => history.load());
  await run((history) => history.write({ text: 'm1', channel: 'sms' }, key));
  await reopen(null);
  await run(() => reads.at(-1)?.resolve(page('a', 'm1')));

  await run((history) => history.undo('m1', key));
  await run((history) => history.narrow('job-1'));

  expect(ids()).toEqual(['a']);
  await answer([]);
});

it('zápis nepřepíše novější stav zprávy z odpovědi čtení, které běželo během něj', async () => {
  const { run, state, answer } = await openedWith(page('a'));

  await run((history) => history.load());
  await run((history) => history.write({ text: 'nova', channel: 'sms' }, key));
  await answer([...page('a'), { ...shown('nova'), status: 'failed' }]);

  expect(state().messages?.map(({ id, status }) => [id, status])).toEqual([
    ['a', 'sent'],
    ['nova', 'failed'],
  ]);
});

it('zpráva zapsaná během čtení jde po jeho doběhnutí vrátit a nevrátí se', async () => {
  const { run, ids, answer } = await openedWith(page('a'));
  await run((history) => history.load());
  await run((history) => history.write({ text: 'nova', channel: 'sms' }, key));
  await answer(page('a', 'nova'));

  await run((history) => history.undo('nova', key));

  expect(ids()).toEqual(['a']);
});
