import { beforeEach, expect, it, vi } from 'vitest';
import { nativeLinkSharer } from './nativeLinkSharer';

/** Falešné `Share.share` z React Native: co dostalo a jak odpoví. */
const shareApi = vi.hoisted(() => ({ calls: [] as unknown[], reply: async (): Promise<unknown> => ({ action: 'sharedAction' }) }));
vi.mock('react-native', () => ({
  Share: {
    share: (content: unknown) => {
      shareApi.calls.push(content);

      return shareApi.reply();
    },
  },
}));

const URL = 'https://portal.example/p/abc123';

beforeEach(() => {
  shareApi.calls = [];
  shareApi.reply = async () => ({ action: 'sharedAction' });
});

it('odkaz předá systémovému sdílení v poli `message`, které čte iOS i Android', async () => {
  await nativeLinkSharer.share(URL);

  expect(shareApi.calls).toEqual([{ message: URL }]);
});

it('zavření share sheetu bez volby není chyba', async () => {
  shareApi.reply = async () => ({ action: 'dismissedAction' });

  await expect(nativeLinkSharer.share(URL)).resolves.toBeUndefined();
});

it('nativní chybu propaguje, ať ji hák převede na větu', async () => {
  const failure = new Error('native');
  shareApi.reply = async () => Promise.reject(failure);

  await expect(nativeLinkSharer.share(URL)).rejects.toBe(failure);
});
