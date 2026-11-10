import { QueryClientProvider } from '@tanstack/react-query';
import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { answer } from '@/api/answer';
import { createQueryClient } from '@/query/createQueryClient';
import { fakeServices } from '@/testSupport/fakeServices';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { renderNative, unmountAll } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import { useServices } from '@/services/ServicesContext';
import { useIdempotentMutation } from './useIdempotentMutation';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

type Mutation = ReturnType<typeof useIdempotentMutation<undefined, unknown>>;

/** Hook nad falešným serverem; `current` je to, co by držela obrazovka. */
async function mounted() {
  const { server, services } = fakeServices(() => ({ status: 200, body: { ok: true } }));
  provideServices(services);
  const hook: { current: Mutation | null } = { current: null };
  function Probe() {
    const { api } = useServices();
    hook.current = useIdempotentMutation((key) => answer(api.POST('/auth/phone/code', { body: { phone: '603118427' }, headers: key.headers() })));

    return null;
  }
  await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <Probe />
    </QueryClientProvider>,
  );

  return { server, hook };
}

it('dvě volání v jednom tiku, než se překreslí stav, odešlou jeden požadavek', async () => {
  const { server, hook } = await mounted();

  await act(async () => {
    hook.current?.mutate(undefined);
    hook.current?.mutate(undefined);
  });

  expect(server.requests).toHaveLength(1);
});

it('další volání projde, až doběhne i asynchronní onSuccess', async () => {
  const { server, hook } = await mounted();
  let finish: () => void = () => undefined;
  const slow = () => new Promise<void>((resolve) => (finish = resolve));

  await act(async () => hook.current?.mutate(undefined, { onSuccess: slow }));
  await act(async () => hook.current?.mutate(undefined));
  expect(server.requests).toHaveLength(1);

  await act(async () => finish());
  await act(async () => hook.current?.mutate(undefined));
  expect(server.requests).toHaveLength(2);
});
