import { expect, it } from 'vitest';
import { RoomHistory } from './RoomHistory';
import type { RoomSource } from './roomSource';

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
