import { onlineManager } from '@tanstack/react-query';
import { afterEach, expect, it } from 'vitest';
import { networkFailure } from '@/api/rejection';
import { RoomHistory } from './RoomHistory';
import { ROOM_PAGE, type RoomMessage, type RoomSource } from './roomSource';

afterEach(() => onlineManager.setOnline(true));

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
  /** Stav, se kterým server zprávu po „Vrátit“ vrátí. */
  const undoing = { status: 'undone' as RoomMessage['status'] };
  const source: RoomSource = {
    room: async () => ({ id: 'room', person: null, jobs: [], channels: offer.channels, reply_channel: null, reply_mode: null }),
    messages: () => new Promise((resolve) => reads.push(resolve)),
    write: async ({ text }) => shown(text),
    undo: async (id) => ({ ...shown(id), status: undoing.status }),
  };
  const history = new RoomHistory(source, null);
  const ids = () => history.state().messages?.map(({ id }) => id);
  /** Pustí nejstarší čekající čtení a počká, až ho historie zpracuje. */
  const answer = async (messages: readonly RoomMessage[]) => {
    reads.shift()?.(messages);
    await new Promise((resolve) => setImmediate(resolve));
  };

  return { history, ids, answer, offer, undoing };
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

it('nový pokus vrácený do „neznámý“ v historii zůstane se stavem z odpovědi', async () => {
  const { history, ids, undoing } = await opened(page('a', 'b'));
  undoing.status = 'unknown';

  const returned = await history.undo('b', key);

  expect(returned.status).toBe('unknown');
  expect(ids()).toEqual(['a', 'b']);
  expect(history.state().messages?.map(({ status }) => status)).toEqual(['sent', 'unknown']);
});

it('nový pokus vrácený do „neznámý“ během načítání nepřepíše odpověď čtení, která ho ještě vede jako čekající', async () => {
  const { history, answer, undoing } = await opened(page('a', 'b'));
  undoing.status = 'unknown';

  const load = history.load();
  await history.undo('b', key);
  await answer([shown('a'), { ...shown('b'), status: 'queued', undo_until: '2026-11-04T15:01:00.000000Z' }]);
  await load;

  expect(history.state().messages?.map(({ id, status, undo_until }) => [id, status, undo_until])).toEqual([['a', 'sent', null], ['b', 'unknown', null]]);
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
  const replies = [Promise.reject(networkFailure), Promise.resolve({ id: 'room', person: null, jobs: [], channels: [], reply_channel: null, reply_mode: null })];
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

/** Historie po načtení `a`, `b`, jejíž další čtení zpráv dopadne podle toho, co jim test pošle. */
async function narrowing() {
  const reads: { resolve: (messages: readonly RoomMessage[]) => void; reject: (failure: unknown) => void }[] = [];
  let first = true;
  const source: RoomSource = {
    room: async () => ({ id: 'room', person: null, jobs: [], channels: [], reply_channel: null, reply_mode: null }),
    messages: () => {
      if (first) {
        first = false;

        return Promise.resolve(page('a', 'b'));
      }

      return new Promise((resolve, reject) => reads.push({ resolve, reject }));
    },
    write: async ({ text }) => shown(text),
    undo: async (id) => ({ ...shown(id), status: 'undone' }),
  };
  const history = new RoomHistory(source, null);
  await history.load();
  const ids = () => history.state().messages?.map(({ id }) => id);

  return { history, ids, reads };
}

it('zpráva zapsaná během čtení filtru, které přeruší výpadek, se s vrácenou historií neztratí', async () => {
  const { history, ids, reads } = await narrowing();
  const narrowed = history.narrow('job');
  await history.write({ text: 'nova', channel: 'sms' }, key);

  reads[0]?.reject(networkFailure);
  await narrowed;

  expect(ids()).toEqual(['a', 'b', 'nova']);
  expect(history.state().jobId).toBeNull();
});

it('vrácení hasOlder platí i po přerušeném filtru', async () => {
  const { history, reads } = await narrowing();
  const more = history.load();
  reads[0]?.resolve(fullPageEndingWith('a'));
  await more;
  expect(history.state().hasOlder).toBe(true);

  const narrowed = history.narrow('job');
  expect(history.state().hasOlder).toBe(false);
  reads[1]?.reject(networkFailure);
  await narrowed;

  expect(history.state().hasOlder).toBe(true);
});

it('výpadek staršího filtru nevrátí historii, když řemeslník mezitím zvolil jiný', async () => {
  const { history, ids, reads } = await narrowing();
  const first = history.narrow('job-1');
  const second = history.narrow('job-2');

  reads[0]?.reject(networkFailure);
  await first;
  expect(history.state()).toMatchObject({ jobId: 'job-2', messages: null, loading: true, failure: null });

  reads[1]?.resolve(page('c'));
  await second;
  expect(ids()).toEqual(['c']);
  expect(history.state().jobId).toBe('job-2');
});

it('výpadek po dvou filtrech vrátí poslední zobrazené zprávy i jejich zúžení, ne jen to z prvního ťuknutí', async () => {
  const { history, ids, reads } = await narrowing();
  const first = history.narrow('job-1');
  const second = history.narrow('job-2');

  reads[1]?.reject(networkFailure);
  await second;
  reads[0]?.reject(networkFailure);
  await first;

  expect(history.state()).toMatchObject({ jobId: null, loading: false, failure: networkFailure });
  expect(ids()).toEqual(['a', 'b']);
});

it('druhé ťuknutí bez signálu, když první čtení visí: vrátí se poslední zobrazené a pozdní odpověď se zahodí', async () => {
  const { history, ids, reads } = await narrowing();
  const first = history.narrow('job-1');
  onlineManager.setOnline(false);

  await history.narrow('job-2');

  expect(history.state()).toMatchObject({ jobId: null, loading: false, failure: null });
  expect(ids()).toEqual(['a', 'b']);
  expect(reads).toHaveLength(1);

  reads[0]?.resolve(page('c'));
  await first;
  expect(ids()).toEqual(['a', 'b']);
  expect(history.state().jobId).toBeNull();
});

it('signál přišel během čtení filtru a obnova po něm spadla: vrátí se poslední zobrazené', async () => {
  const { history, ids, reads } = await narrowing();
  const narrowed = history.narrow('job');
  void history.reconnected();

  reads[0]?.reject(networkFailure);
  await narrowed;
  await new Promise((resolve) => setImmediate(resolve));
  expect(history.state()).toMatchObject({ jobId: 'job', messages: null, loading: true });

  reads[1]?.reject(networkFailure);
  await new Promise((resolve) => setImmediate(resolve));

  expect(history.state()).toMatchObject({ jobId: null, loading: false, failure: networkFailure });
  expect(ids()).toEqual(['a', 'b']);
});

it('po úspěšném čtení se starší stav zapomene: další výpadek vrací to, co bylo vidět naposledy', async () => {
  const { history, ids, reads } = await narrowing();
  const first = history.narrow('job-1');
  reads[0]?.resolve(page('c'));
  await first;

  const second = history.narrow('job-2');
  reads[1]?.reject(networkFailure);
  await second;

  expect(history.state().jobId).toBe('job-1');
  expect(ids()).toEqual(['c']);
});

it('bez signálu po úspěšném čtení není co vracet: zobrazené zůstává', async () => {
  const { history, ids, reads } = await narrowing();
  const first = history.narrow('job-1');
  reads[0]?.resolve(page('c'));
  await first;
  onlineManager.setOnline(false);

  await history.narrow('job-2');

  expect(history.state().jobId).toBe('job-1');
  expect(ids()).toEqual(['c']);
});

it('po návratu se starý stav zapomene: dočtené zprávy další ťuknutí bez signálu nesmaže', async () => {
  const { history, ids, reads } = await narrowing();
  const more = history.load();
  reads[0]?.resolve(fullPageEndingWith('a'));
  await more;
  const narrowed = history.narrow('job');
  reads[1]?.reject(networkFailure);
  await narrowed;
  const older = history.older();
  reads[2]?.resolve(page('z'));
  await older;
  onlineManager.setOnline(false);

  await history.narrow('job');

  expect(ids()?.[0]).toBe('z');
});

it('zpráva zapsaná mezi dvěma čteními se při návratu k poslednímu stavu neztratí', async () => {
  const { history, ids, reads } = await narrowing();
  const first = history.narrow('job-1');
  await history.write({ text: 'nova', channel: 'sms' }, key);
  const second = history.narrow('job-2');

  reads[1]?.reject(networkFailure);
  await second;
  reads[0]?.reject(networkFailure);
  await first;

  expect(ids()).toEqual(['a', 'b', 'nova']);
});

it('zpráva vrácená mezi dvěma čteními se při návratu k poslednímu stavu neobjeví', async () => {
  const { history, ids, reads } = await narrowing();
  const first = history.narrow('job-1');
  await history.undo('a', key);
  const second = history.narrow('job-2');

  reads[1]?.reject(networkFailure);
  await second;
  reads[0]?.reject(networkFailure);
  await first;

  expect(ids()).toEqual(['b']);
});

it('výpadek filtru bez dat k vrácení zůstane chybou s „Zkusit znovu“', async () => {
  const replies: Promise<readonly RoomMessage[]>[] = [Promise.reject(networkFailure), Promise.resolve(page('c'))];
  const source: RoomSource = {
    room: async () => ({ id: 'room', person: null, jobs: [], channels: [], reply_channel: null, reply_mode: null }),
    messages: () => replies.shift() ?? Promise.reject(networkFailure),
    write: async () => Promise.reject(networkFailure),
    undo: async () => Promise.reject(networkFailure),
  };
  const history = new RoomHistory(source, null);

  await history.narrow('job');

  expect(history.state()).toMatchObject({ jobId: 'job', messages: null, failure: networkFailure, crash: null });
});

it('zastaralé čtení filtru nepřepíše zprávy, které mezitím došly, když pak spadlo dočtení', async () => {
  const { history, ids, reads } = await narrowing();
  const first = history.narrow('job');
  const second = history.narrow('job');
  reads[1]?.resolve(fullPageEndingWith('c'));
  await second;
  const older = history.older();
  reads[2]?.reject(networkFailure);
  await older;
  expect(history.state().failure).toBe(networkFailure);

  reads[0]?.reject(networkFailure);
  await first;

  expect(ids()?.[0]).toBe('c');
  expect(history.state().jobId).toBe('job');
});

it('bez signálu a bez zpráv k zachování filtr dál zkusí načíst a řekne proč ne', async () => {
  onlineManager.setOnline(false);
  const source: RoomSource = {
    room: async () => ({ id: 'room', person: null, jobs: [], channels: [], reply_channel: null, reply_mode: null }),
    messages: () => Promise.reject(networkFailure),
    write: async () => Promise.reject(networkFailure),
    undo: async () => Promise.reject(networkFailure),
  };
  const history = new RoomHistory(source, null);

  await history.narrow('job');

  expect(history.state()).toMatchObject({ jobId: 'job', messages: null, failure: networkFailure });
});
