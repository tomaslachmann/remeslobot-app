import { afterEach, expect, it, vi } from 'vitest';
import { byLabel, renderNative, textsOf, unmountAll } from '@/testSupport/renderNative';
import { ListRow } from './ListRow';

const fontScale = vi.hoisted(() => ({ value: 1 }));

vi.mock('react-native', async () => {
  const mock = (await import('@/testSupport/nativeMock')).reactNativeMock;

  return { ...mock, useWindowDimensions: () => ({ width: 390, height: 844, scale: 3, fontScale: fontScale.value }) };
});
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

afterEach(unmountAll);

const styleOf = (row: Awaited<ReturnType<typeof renderNative>>, label: string) => Object.assign({}, ...[byLabel(row, label)?.props.style].flat(Infinity).filter(Boolean));

it('při velkém písmu je obsah vpravo pod textem, čtečka čte totéž a ve stejném pořadí', async () => {
  fontScale.value = 3;
  const large = await renderNative(<ListRow title="Náklady" subtitle="Bez dokladu" trailing={{ kind: 'value', text: '23 450 Kč' }} />);
  fontScale.value = 1;
  const normal = await renderNative(<ListRow title="Náklady" subtitle="Bez dokladu" trailing={{ kind: 'value', text: '23 450 Kč' }} />);

  expect(styleOf(large, 'Náklady, Bez dokladu, 23 450 Kč')).toMatchObject({ flexDirection: 'column', alignItems: 'flex-start' });
  expect(styleOf(normal, 'Náklady, Bez dokladu, 23 450 Kč')).toMatchObject({ flexDirection: 'row' });
  expect(textsOf(large)).toEqual(textsOf(normal));
});

it('těsně pod prahem zůstává řádek vedle sebe', async () => {
  fontScale.value = 1.4;
  const row = await renderNative(<ListRow title="Náklady" trailing={{ kind: 'value', text: '23 450 Kč' }} />);

  expect(styleOf(row, 'Náklady, 23 450 Kč')).toMatchObject({ flexDirection: 'row' });
});
