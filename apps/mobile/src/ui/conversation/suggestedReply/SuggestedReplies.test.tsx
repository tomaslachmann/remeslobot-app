import { afterEach, expect, it, vi } from 'vitest';
import { buttonNamed, renderNative, tap, unmountAll } from '../../../testSupport/renderNative';
import { SuggestedReplies, type SuggestedReply } from './SuggestedReplies';

vi.mock('react-native', async () => (await import('../../../testSupport/nativeMock')).reactNativeMock);
vi.mock('../../icon/Icon', async () => (await import('../../../testSupport/nativeMock')).iconMock);

afterEach(unmountAll);

const replies: SuggestedReply[] = [{ label: 'Jo, od 1. prosince.' }, { label: 'Zavolám mu sám.', icon: 'phone' }];

it('ťuknutí na navrhovanou odpověď ji pošle obrazovce', async () => {
  const onReply = vi.fn();
  const screen = await renderNative(<SuggestedReplies replies={replies} onReply={onReply} />);

  await tap(buttonNamed(screen, 'Zavolám mu sám.'));

  expect(onReply).toHaveBeenCalledExactlyOnceWith(replies[1]);
});

it('vypnutá odpověď ťuknutí nepustí', async () => {
  const onReply = vi.fn();
  const screen = await renderNative(<SuggestedReplies replies={replies} onReply={onReply} disabled />);

  await tap(buttonNamed(screen, 'Jo, od 1. prosince.'));

  expect(onReply).not.toHaveBeenCalled();
});
