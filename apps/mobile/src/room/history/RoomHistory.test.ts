import { expect, it } from 'vitest';
import { RoomHistory } from './RoomHistory';
import type { RoomSource } from './roomSource';

it('chyba v kódu se neschová za proužek „Zkus to znovu“', async () => {
  const broken: RoomSource = {
    room: async () => Promise.reject(new TypeError('room.person is undefined')),
    messages: async () => [],
  };
  const history = new RoomHistory(broken, null);

  await expect(history.load()).rejects.toThrow(TypeError);
  expect(history.state().failure).toBeNull();
});
