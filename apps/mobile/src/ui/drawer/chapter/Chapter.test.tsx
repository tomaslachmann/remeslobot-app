import { afterEach, expect, it, vi } from 'vitest';
import { readableOf, renderNative, textsOf, unmountAll, visibleToReaderOf } from '../../../testSupport/renderNative';
import { Chapter } from './Chapter';

vi.mock('react-native', async () => (await import('../../../testSupport/nativeMock')).reactNativeMock);
vi.mock('../../icon/Icon', async () => (await import('../../../testSupport/nativeMock')).iconMock);

afterEach(unmountAll);

const steps = [
  { state: 'done', label: 'Zaměření · 24,6 m²', note: '29. 10.' },
  { state: 'waiting', label: 'Pokládka', note: 'čeká na souhlas' },
] as const;

it('otevřená kapitola ukáže název, stav slovem a kroky s datem nebo důvodem', async () => {
  const chapter = await renderNative(<Chapter state="open" title="Podlaha 2026" badge="inProgress" steps={steps} />);

  expect(textsOf(chapter)).toEqual(['Podlaha 2026', 'Rozdělaná', 'Zaměření · 24,6 m²', '29. 10.', 'Pokládka', 'čeká na souhlas']);
});

it('čtečka přečte název kapitoly jako nadpis a každý krok jako celek i se stavem', async () => {
  const chapter = await renderNative(<Chapter state="open" title="Podlaha 2026" badge="inProgress" steps={steps} />);

  expect(visibleToReaderOf(chapter).find((node) => node.props.accessibilityRole === 'header')?.children).toEqual(['Podlaha 2026']);
  expect(readableOf(chapter).map((node) => node.props.accessibilityLabel)).toEqual(['Zaměření · 24,6 m², hotovo 29. 10.', 'Pokládka, čeká na souhlas']);
});

it('uzavřená kapitola se sbalí na řádek se stavem, bez kroků', async () => {
  const chapter = await renderNative(<Chapter state="closed" title="Koupelna 2024" summary="obklad · 22 300 Kč" badge="paid" />);

  expect(textsOf(chapter)).toEqual(['Koupelna 2024', 'obklad · 22 300 Kč', 'Zaplaceno']);
  expect(readableOf(chapter).map((node) => node.props.accessibilityLabel)).toEqual(['Koupelna 2024, obklad · 22 300 Kč, Zaplaceno']);
});
