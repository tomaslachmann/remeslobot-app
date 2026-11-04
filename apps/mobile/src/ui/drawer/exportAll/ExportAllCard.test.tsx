import { afterEach, expect, it, vi } from 'vitest';
import { buttonNamed, renderNative, tap, textsOf, unmountAll } from '../../../testSupport/renderNative';
import { ExportAllCard } from './ExportAllCard';

vi.mock('react-native', async () => (await import('../../../testSupport/nativeMock')).reactNativeMock);
vi.mock('../../icon/Icon', async () => (await import('../../../testSupport/nativeMock')).iconMock);

afterEach(unmountAll);

it('„Stáhnout“ spustí export celého Šuplíku', async () => {
  const onDownload = vi.fn();
  const card = await renderNative(<ExportAllCard onDownload={onDownload} />);

  await tap(buttonNamed(card, 'Stáhnout'));

  expect(onDownload).toHaveBeenCalledOnce();
  expect(textsOf(card)).toEqual(['Odnes si všechno', 'kdykoli, bez podmínek', 'Stáhnout']);
});

it('při přípravě exportu čtečka slyší, že tlačítko pracuje, a znovu ťuknout nejde', async () => {
  const onDownload = vi.fn();
  const card = await renderNative(<ExportAllCard onDownload={onDownload} busy />);

  await tap(buttonNamed(card, 'Stáhnout'));

  expect(onDownload).not.toHaveBeenCalled();
  expect(buttonNamed(card, 'Stáhnout')?.props.accessibilityState).toMatchObject({ busy: true });
});
