import type { RefObject } from 'react';
import { act } from 'react';
import type { FlatList } from 'react-native';
import { afterEach, expect, it, vi } from 'vitest';
import { renderNative, rerenderNative, unmountAll } from '@/testSupport/renderNative';
import { useScrollToRow } from './useScrollToRow';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);

afterEach(unmountAll);

type Row = { readonly key: string };
type Scroller = ReturnType<typeof useScrollToRow<Row>>;

const scrollToIndex = vi.fn();
const list = { current: { scrollToIndex } } as unknown as RefObject<FlatList<Row> | null>;
let scroller: Scroller;

function Probe({ rows }: { readonly rows: readonly Row[] }) {
  scroller = useScrollToRow(list, rows, 0);

  return null;
}

it('řádek opravdu zmizel: opakování nejede na index -1 a cíl končí', async () => {
  await renderNative(<Probe rows={[{ key: 'a' }, { key: 'b' }]} />);
  await act(async () => scroller.scrollToRow('b'));
  expect(scrollToIndex).toHaveBeenCalledTimes(1);

  await rerenderNative(<Probe rows={[{ key: 'a' }]} />);
  await act(async () => scroller.retry());

  expect(scrollToIndex).toHaveBeenCalledTimes(1);
  expect(scroller.scrollTarget()).toBeNull();
});
