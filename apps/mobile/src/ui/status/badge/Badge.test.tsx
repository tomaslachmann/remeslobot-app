import { afterEach, expect, it, vi } from 'vitest';
import { byType, renderNative, textsOf, unmountAll } from '../../../testSupport/renderNative';
import { Badge } from './Badge';
import { badgeKinds, type BadgeKindName } from './badgeKinds';

vi.mock('react-native', async () => (await import('../../../testSupport/nativeMock')).reactNativeMock);
vi.mock('../../icon/Icon', async () => {
  const { createElement } = await import('react');
  return { Icon: (props: object) => createElement('Icon', props) };
});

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
