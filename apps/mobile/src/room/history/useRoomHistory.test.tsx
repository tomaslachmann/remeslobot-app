import { expect, it, vi } from 'vitest';
import { networkFailure } from '@/api/rejection';
import { fullPageEndingWith, key, openedWith, page, shown } from '@/testSupport/roomHistory';
import { setUpRoomScreen } from '@/testSupport/roomScreen';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

/*
 * Historie místnosti nad TanStack Query (#559): zápis a vrácení během čtení, dočítání starších
 * a obnovení. Souběhy, které obrazovka sama nevyvolá spolehlivě, jdou přes šev hooku.
 */

setUpRoomScreen();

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
