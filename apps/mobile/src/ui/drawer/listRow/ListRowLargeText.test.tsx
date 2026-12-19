import { afterEach, expect, it, vi } from 'vitest';
import type { TestInstance } from 'test-renderer';
import { byLabel, byType, renderNative, textsOf, unmountAll } from '@/testSupport/renderNative';
import { Icon } from '@/ui/icon/Icon';
import { colors } from '@/ui/theme';
import { ListRow } from './ListRow';

const fontScale = vi.hoisted(() => ({ value: 1 }));

vi.mock('react-native', async () => {
  const mock = (await import('@/testSupport/nativeMock')).reactNativeMock;

  return { ...mock, useWindowDimensions: () => ({ width: 390, height: 844, scale: 3, fontScale: fontScale.value }) };
});
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

afterEach(unmountAll);

const styleOf = (row: Awaited<ReturnType<typeof renderNative>>, label: string) => Object.assign({}, ...[byLabel(row, label)?.props.style].flat(Infinity).filter(Boolean));

const textOf = (row: TestInstance, text: string) => byType(row, 'Text').find((node) => node.children.includes(text));
/** Je text vpravo ve stejném sloupci jako název (pod ním), nebo vedle něj? */
const isBelowTitle = (row: TestInstance, title: string, trailing: string) => textOf(row, title)?.parent === textOf(row, trailing)?.parent?.parent;

it('při velkém písmu je text vpravo pod názvem, čtečka čte totéž a ve stejném pořadí', async () => {
  const props = { title: 'Náklady', subtitle: 'Bez dokladu', trailing: { kind: 'value', text: '23 450 Kč' } } as const;
  fontScale.value = 3;
  const large = await renderNative(<ListRow {...props} />);
  fontScale.value = 1;
  const normal = await renderNative(<ListRow {...props} />);

  expect(isBelowTitle(large, 'Náklady', '23 450 Kč')).toBe(true);
  expect(isBelowTitle(normal, 'Náklady', '23 450 Kč')).toBe(false);
  expect(textsOf(large)).toEqual(textsOf(normal));
});

it('těsně pod prahem zůstává text vpravo vedle názvu', async () => {
  fontScale.value = 1.4;
  const row = await renderNative(<ListRow title="Náklady" trailing={{ kind: 'value', text: '23 450 Kč' }} />);

  expect(isBelowTitle(row, 'Náklady', '23 450 Kč')).toBe(false);
});

it('řádek s avatarem a samotnou šipkou se při velkém písmu neskládá: avatar i šipka zůstávají vedle jména', async () => {
  fontScale.value = 3;
  const row = await renderNative(<ListRow leading={<Icon name="chevron" size={20} tint={colors.text.gray} />} title="Karel Beneš" onPress={() => {}} />);
  const pressable = styleOf(row, 'Karel Beneš');

  expect(pressable).toMatchObject({ flexDirection: 'row' });
  expect(pressable).not.toMatchObject({ flex: 0 });
  expect(byType(row, 'Icon')).toHaveLength(2);
  expect(byType(row, 'Icon').every((icon) => icon.parent?.parent === byLabel(row, 'Karel Beneš') || icon.parent === byLabel(row, 'Karel Beneš'))).toBe(true);
});

it('řádek s akcí jde při velkém písmu pod text, čtečka čte totéž ve stejném pořadí', async () => {
  const props = { title: 'Faktura', subtitle: 'Částka a položky', action: { label: 'Změnit', onPress: () => {} } };
  fontScale.value = 3;
  const large = await renderNative(<ListRow {...props} />);
  fontScale.value = 1;
  const normal = await renderNative(<ListRow {...props} />);

  expect(styleOf(large, 'Faktura, Částka a položky')).toMatchObject({ flex: 0, alignSelf: 'stretch' });
  expect(styleOf(normal, 'Faktura, Částka a položky')).toMatchObject({ flex: 1 });
  expect(textsOf(large)).toEqual(textsOf(normal));
});
