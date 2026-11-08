import { expect, it } from 'vitest';
import { networkFailure } from '@/api/rejection';
import { RoomHistory } from './RoomHistory';
import { ROOM_PAGE, type RoomMessage, type RoomSource } from './roomSource';

it('chyba v kódu se neschová za proužek „Zkus to znovu“ ani za věčné kolečko', async () => {
  const bug = new TypeError('room.person is undefined');
  const broken: RoomSource = {
    room: async () => Promise.reject(bug),
    messages: async () => [],
    write: async () => Promise.reject(bug),
    undo: async () => Promise.reject(bug),
  };
  const history = new RoomHistory(broken, null);

  await expect(history.load()).resolves.toBeUndefined();
  expect(history.state()).toMatchObject({ failure: null, loading: false, crash: { error: bug } });
});

const person = { author_person_id: null, author_name: null, author_short_name: null, author_identifier: null };
const shown = (id: string): RoomMessage => ({ id, author_kind: 'tradesman', ...person, channel: 'sms', body: id, job_id: null, status: 'sent', undo_until: null, created_at: '2026-11-04T15:00:00.000000Z' });
const key = { 'Idempotency-Key': 'key' };
const page = (...ids: string[]) => ids.map(shown);
const fullPageEndingWith = (first: string) => [shown(first), ...Array.from({ length: ROOM_PAGE - 1 }, (_, index) => shown(`p${index}`))];

/** Historie nad zdrojem, jehož čtení zpráv test pouští ručně; zápis i vrácení odpoví hned. */
function harness() {
  const reads: ((messages: readonly RoomMessage[]) => void)[] = [];
  const offer = { channels: [] as string[] };
  const source: RoomSource = {
    room: async () => ({ id: 'room', person: null, jobs: [], channels: offer.channels, reply_channel: null }),
    messages: () => new Promise((resolve) => reads.push(resolve)),
    write: async ({ text }) => shown(text),
    undo: async (id) => ({ ...shown(id), status: 'undone' }),
  };
  const history = new RoomHistory(source, null);
  const ids = () => history.state().messages?.map(({ id }) => id);
  /** Pustí nejstarší čekající čtení a počká, až ho historie zpracuje. */
  const answer = async (messages: readonly RoomMessage[]) => {
    reads.shift()?.(messages);
    await new Promise((resolve) => setImmediate(resolve));
  };

  return { history, ids, answer, offer };
}

async function opened(first: readonly RoomMessage[]) {
  const context = harness();
  const loaded = context.history.load();
  await context.answer(first);
  await loaded;

  return context;
}

it('zpráva zapsaná během dočítání starších se neztratí', async () => {
  const { history, ids, answer } = await opened(fullPageEndingWith('a'));

  const older = history.older();
  await history.write({ text: 'nova', channel: 'sms' }, key);
  await answer(page('stara'));
  await older;

  expect(ids()?.[0]).toBe('stara');
  expect(ids()?.at(-1)).toBe('nova');
});

it('zpráva vrácená během dočítání starších se neobjeví znovu', async () => {
  const { history, ids, answer } = await opened(fullPageEndingWith('a'));

  const older = history.older();
  await history.undo('p3', key);
  await answer(page('stara'));
  await older;

  expect(ids()).not.toContain('p3');
});

it('zpráva zapsaná během načítání zůstane a vrácená se neobjeví', async () => {
  const { history, ids, answer } = await opened(page('a', 'b'));

  const load = history.load();
  await history.write({ text: 'nova', channel: 'sms' }, key);
  await history.undo('b', key);
  await answer(page('a', 'b'));
  await load;

  expect(ids()).toEqual(['a', 'nova']);
});

it('zapsaná zpráva, kterou odpověď čtení už má, se nezdvojí', async () => {
  const { history, ids, answer } = await opened(page('a'));

  const load = history.load();
  await history.write({ text: 'nova', channel: 'sms' }, key);
  await answer(page('a', 'nova'));
  await load;

  expect(ids()).toEqual(['a', 'nova']);
});

it('opakované načtení nechá dočtené starší stránky a jejich hasOlder', async () => {
  const { history, ids, answer } = await opened(fullPageEndingWith('a'));
  const older = history.older();
  await answer([shown('stara'), ...Array.from({ length: ROOM_PAGE - 1 }, (_, index) => shown(`o${index}`))]);
  await older;
  const count = ids()?.length;

  const load = history.load();
  await answer(fullPageEndingWith('a'));
  await load;

  expect(ids()?.length).toBe(count);
  expect(ids()?.[0]).toBe('stara');
  expect(history.state().hasOlder).toBe(true);
});

it('když čerstvá stránka na známé zprávy nenavazuje, zůstane jen ona', async () => {
  const { history, ids, answer } = await opened(page('a', 'b'));

  const load = history.load();
  await answer(page('x', 'y'));
  await load;

  expect(ids()).toEqual(['x', 'y']);
});

it('běžící načtení nepřepíše hlavičku, kterou mezitím obnovil refreshRoom', async () => {
  const { history, answer, offer } = await opened(page('a'));

  const load = history.load();
  offer.channels = ['email'];
  await history.refreshRoom();
  await answer(page('a'));
  await load;

  expect(history.state().room?.channels).toEqual(['email']);
});

it('když je dočteno všechno, opakované načtení hasOlder nezapne', async () => {
  const { history, answer } = await opened(fullPageEndingWith('a'));
  const older = history.older();
  await answer(page('stara'));
  await older;
  expect(history.state().hasOlder).toBe(false);

  const load = history.load();
  await answer(fullPageEndingWith('a'));
  await load;

  expect(history.state().hasOlder).toBe(false);
});

it('dávno zapsaná zpráva, která v další odpovědi není, se na konec nepřipojí', async () => {
  const { history, ids, answer } = await opened(page('a', 'b'));
  await history.write({ text: 'stara-zapsana', channel: 'sms' }, key);

  const load = history.load();
  await answer(page('b', 'c'));
  await load;

  expect(ids()).toEqual(['a', 'b', 'c']);
});

it('„Zkusit znovu“ obnovení hlavičky po úspěchu proužek nenechá viset', async () => {
  const replies = [Promise.reject(networkFailure), Promise.resolve({ id: 'room', person: null, jobs: [], channels: [], reply_channel: null })];
  const source: RoomSource = {
    room: () => replies.shift() ?? Promise.reject(networkFailure),
    messages: async () => [],
    write: async () => Promise.reject(networkFailure),
    undo: async () => Promise.reject(networkFailure),
  };
  const history = new RoomHistory(source, null);

  await history.refreshRoom();
  expect(history.state().failure).toBe(networkFailure);

  await history.retry();

  expect(history.state().failure).toBeNull();
});
