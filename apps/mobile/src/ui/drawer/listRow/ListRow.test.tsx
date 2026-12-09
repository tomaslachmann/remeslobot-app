import { afterEach, expect, it, vi } from 'vitest';
import { buttonNamed, byLabel, byType, labelledOf, readableOf, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { Avatar } from '@/ui/identity/avatar/Avatar';
import { CategoryTile } from '@/ui/drawer/category/CategoryTile';
import { ListRow } from './ListRow';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

afterEach(unmountAll);

const jana = <Avatar kind="person" personId="0192f0c1-7a3e-7000-8000-000000000003" initials="JH" name="Jana Horáková" size="small" />;
const iconsOf = (row: Awaited<ReturnType<typeof renderNative>>) => byType(row, 'Icon').map((icon) => icon.props.name);

it('ťuknutí na řádek otevře detail', async () => {
  const onPress = vi.fn();
  const row = await renderNative(<ListRow leading={jana} title="Jana Horáková" subtitle="Podlaha 2026" onPress={onPress} />);

  await tap(byLabel(row, 'Jana Horáková, Podlaha 2026'));

  expect(onPress).toHaveBeenCalledOnce();
});

it('neaktivní řádek ťuknutí nepustí a čtečce řekne, že je nedostupný', async () => {
  const onPress = vi.fn();
  const row = await renderNative(<ListRow title="Jana Horáková" onPress={onPress} disabled />);

  await tap(byLabel(row, 'Jana Horáková'));

  expect(onPress).not.toHaveBeenCalled();
  expect(byLabel(row, 'Jana Horáková')?.props.accessibilityState).toEqual({ disabled: true });
});

it('řádek s ťuknutím a bez obsahu vpravo má šipku, řádek bez ťuknutí ne', async () => {
  const opens = await renderNative(<ListRow leading={jana} title="Jana Horáková" onPress={vi.fn()} />);
  const plain = await renderNative(<ListRow leading={jana} title="Jana Horáková" />);

  expect(iconsOf(opens)).toEqual(['chevron']);
  expect(iconsOf(plain)).toEqual([]);
});

it('řádek bez ťuknutí čtečka nečte jako tlačítko, nic neslibuje', async () => {
  const plain = await renderNative(<ListRow leading={jana} title="Jana Horáková" subtitle="Podlaha 2026" />);

  expect(readableOf(plain).map((node) => [node.props.accessibilityRole, node.props.accessibilityLabel])).toEqual([[undefined, 'Jana Horáková, Podlaha 2026']]);
});

it('avatar vlevo čtečka přeskočí, jméno přečte jednou z názvu řádku', async () => {
  const row = await renderNative(<ListRow leading={jana} title="Jana Horáková" subtitle="Podlaha 2026" onPress={vi.fn()} />);

  expect(readableOf(row).map((node) => [node.props.accessibilityRole, node.props.accessibilityLabel])).toEqual([['button', 'Jana Horáková, Podlaha 2026']]);
});

it.each([
  [{ kind: 'value', text: 'za 2 dny' } as const, ['Út 9:00 · Kučerová', 'obhlídka kuchyně', 'za 2 dny'], 'Út 9:00 · Kučerová, obhlídka kuchyně, za 2 dny'],
  [{ kind: 'badge', badge: 'overdue' } as const, ['Út 9:00 · Kučerová', 'obhlídka kuchyně', 'Po splatnosti'], 'Út 9:00 · Kučerová, obhlídka kuchyně, Po splatnosti'],
  [{ kind: 'amount', amount: '2 375', badge: 'overdue' } as const, ['Út 9:00 · Kučerová', 'obhlídka kuchyně', '2 375', 'Po splatnosti'], 'Út 9:00 · Kučerová, obhlídka kuchyně, 2 375, Po splatnosti'],
  [{ kind: 'price', price: '8 400' } as const, ['Út 9:00 · Kučerová', 'obhlídka kuchyně', '8 400'], 'Út 9:00 · Kučerová, obhlídka kuchyně, 8 400'],
])('obsah vpravo %o řádek ukáže místo šipky a čtečka ho přečte s řádkem', async (trailing, texts, spoken) => {
  const row = await renderNative(<ListRow leading={<CategoryTile category="appointment" />} title="Út 9:00 · Kučerová" subtitle="obhlídka kuchyně" trailing={trailing} onPress={vi.fn()} />);

  expect(textsOf(row)).toEqual(texts);
  expect(iconsOf(row)).not.toContain('chevron');
  expect(readableOf(row).map((node) => node.props.accessibilityLabel)).toEqual([spoken]);
});

it('akce vpravo je samostatné tlačítko: spustí akci, ne řádek', async () => {
  const connect = vi.fn();
  const openRow = vi.fn();
  const row = await renderNative(
    <ListRow leading={<CategoryTile category="system" icon="bank" />} title="Banka" subtitle="jen příchozí platby" action={{ label: 'Připojit', onPress: connect }} onPress={openRow} />,
  );

  await tap(buttonNamed(row, 'Připojit'));

  expect(connect).toHaveBeenCalledOnce();
  expect(openRow).not.toHaveBeenCalled();
  expect(labelledOf(row).map((node) => node.props.accessibilityLabel)).toEqual(['Banka, jen příchozí platby', 'Připojit']);
});

it('bez avataru nebo dlaždice řádek ukáže jen text a čtečka přečte název', async () => {
  const row = await renderNative(<ListRow title="e-mail" />);

  expect(textsOf(row)).toEqual(['e-mail']);
  expect(labelledOf(row).map((node) => node.props.accessibilityLabel)).toEqual(['e-mail']);
});

it('`spoken` řekne čtečka místo názvu, oko vidí název', async () => {
  const row = await renderNative(<ListRow title="Pro zákazníka · Jana" spoken="Pro zákazníka, Jana" />);

  expect(textsOf(row)).toEqual(['Pro zákazníka · Jana']);
  expect(labelledOf(row).map((node) => node.props.accessibilityLabel)).toEqual(['Pro zákazníka, Jana']);
});
