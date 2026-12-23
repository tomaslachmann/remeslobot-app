import { useState } from 'react';
import { afterEach, expect, it, vi } from 'vitest';
import RoomRoute from '@/app/(app)/companies/[company]/rooms/[room]';
import { byType, renderNative, rerenderNative, unmountAll } from '@/testSupport/renderNative';

const route = vi.hoisted(() => ({ params: {} as Record<string, string> }));

vi.mock('expo-router', () => ({ useLocalSearchParams: () => route.params }));
// Náhrada obrazovky drží `writing` jen z prvního vykreslení, stejně jako telefon `autoFocus` pole.
vi.mock('@/room/RoomScreen', () => ({
  RoomScreen: function Room({ writing }: { writing: boolean }) {
    const [focused] = useState(writing);

    return <input data-focused={focused} />;
  },
}));

afterEach(unmountAll);

const plain = { company: 'company-1', room: 'room-1' };

async function open(params: Record<string, string>) {
  route.params = params;

  return renderNative(<RoomRoute />);
}

const focusedOf = (screen: Awaited<ReturnType<typeof open>>) => byType(screen, 'input').map((input) => input.props['data-focused']);

it.each([
  ['trasa s `write=1` otevře místnost k psaní', { ...plain, write: '1' }, true],
  ['trasa bez `write` klávesnici nevytahuje', plain, false],
])('%s', async (_case, params, focused) => {
  expect(focusedOf(await open(params))).toEqual([focused]);
});

it('„Napíšu sám“ do už otevřené místnosti dá kurzor do pole', async () => {
  const screen = await open(plain);

  route.params = { ...plain, write: '1' };
  await rerenderNative(<RoomRoute />);

  expect(focusedOf(screen)).toEqual([true]);
});
