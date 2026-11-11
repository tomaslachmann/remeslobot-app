import { afterEach, expect, it, vi } from 'vitest';
import { byType, renderNative, textsOf, unmountAll } from '@/testSupport/renderNative';
import { Badge } from './Badge';
import { badgeKinds, type BadgeKindName } from './badgeKinds';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

afterEach(unmountAll);

it.each(Object.keys(badgeKinds) as BadgeKindName[])('odznak %s ukáže své slovo', async (kind) => {
  expect(textsOf(await renderNative(<Badge kind={kind} />))).toEqual([badgeKinds[kind].label]);
});

it('odznak s ikonou ji ukáže před slovem, Koncept ikonu nemá', async () => {
  const icons = async (kind: BadgeKindName) => byType(await renderNative(<Badge kind={kind} />), 'Icon').map((icon) => icon.props.name);

  expect(await icons('paid')).toEqual(['checkCircle']);
  expect(await icons('overdue')).toEqual(['warningTriangle']);
  expect(await icons('draft')).toEqual([]);
});

it('slova z dat nahradí slovo druhu a vzhled i ikona zůstanou z druhu', async () => {
  const badge = await renderNative(<Badge kind="waitingForYou" text="Čeká na Novákovou" />);

  expect(textsOf(badge)).toEqual(['Čeká na Novákovou']);
  expect(byType(badge, 'Icon').map((icon) => icon.props.name)).toEqual(['clock']);
});
