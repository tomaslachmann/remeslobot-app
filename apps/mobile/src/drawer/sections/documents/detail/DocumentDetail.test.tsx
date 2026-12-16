import { onlineManager, QueryClientProvider } from '@tanstack/react-query';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { createQueryClient } from '@/query/createQueryClient';
import { COMPANY, settle } from '@/testSupport/conversationScreen';
import type { Recorded } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, readableOf, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import { DocumentDetailScreen } from './DocumentDetailScreen';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => {
  resetNativeSystem();
  vi.useFakeTimers({ toFake: ['Date'] });
  vi.setSystemTime(new Date(2026, 10, 10, 12, 0));
});
afterEach(async () => {
  await unmountAll();
  vi.useRealTimers();
  onlineManager.setOnline(true);
});

const DOCUMENT = '0192f0c1-7a3e-7000-8000-0000000000d1';
const STORY_PATH = `/companies/${COMPANY}/documents/${DOCUMENT}/story`;
const LINKS_PATH = `/companies/${COMPANY}/portal-links`;
const URL = 'https://portal.example/p/abc123';
const SHARE = 'Sdílet odkaz';
const BACK = 'Zpět na doklady';

const step = (kind: string, at: string) => ({ kind, at, channel: null, document_id: null });
const story = { steps: [step('issued', '2026-10-29T15:07:00+01:00'), step('sent', '2026-10-29T15:12:00+01:00'), step('opened', '2025-12-30T10:00:00+01:00'), step('something_new', '2026-11-02T09:12:00+01:00')] };

type Reply = { status: number; body?: unknown } | 'network';

async function open(reply: (request: Recorded) => Reply | Promise<Reply>, origin?: 'search') {
  const fake = fakeServices(reply);
  provideServices(fake.services);
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <DocumentDetailScreen companyId={COMPANY} documentId={DOCUMENT} origin={origin} />
    </QueryClientProvider>,
  );
  await settle();

  return { ...fake, screen };
}

const serving = (request: Recorded): Reply => (request.path === LINKS_PATH ? { status: 200, body: { url: URL } } : { status: 200, body: story });

it('čte příběh dokladu a ukáže obecný nadpis, pečeť a kroky odshora nejnovější s dnem a časem; neznámý krok vynechá', async () => {
  const { screen, server } = await open(serving);

  expect(server.requests.map(({ method, path }) => [method, path])).toEqual([['GET', STORY_PATH]]);
  expect(textsOf(screen)).toEqual([
    'Doklady',
    'Doklad',
    'Tohle se už nemění',
    'Otevřít PDF',
    SHARE,
    'Příběh dokladu',
    'Zákazník otevřel v portálu',
    '30. 12. 2025 10:00',
    'Odesláno zákazníkovi',
    '29. 10. 15:12',
    'Vystaveno',
    '29. 10. 15:07',
  ]);
  expect(readableOf(screen).map((node) => node.props.accessibilityLabel)).toContain('Vystaveno, hotovo 29. 10. 15:07');
});

it('v adrese ani v hlavičce není nic o zákazníkovi: nadpis je „Doklad“ a pečeť je až po načtení příběhu', async () => {
  const { screen } = await open(() => new Promise<Reply>(() => undefined));

  expect(textsOf(screen)).not.toContain('Tohle se už nemění');
  expect(textsOf(screen)).toContain('Doklad');
});

it('neexistující nebo cizí doklad (404): pečeť se neukáže, věta serveru a „Zkusit znovu“; PDF a Sdílet zůstávají', async () => {
  const { screen } = await open(() => ({ status: 404, body: { message: 'Tohle jsem nenašla.' } }));

  expect(textsOf(screen)).not.toContain('Tohle se už nemění');
  expect(buttonNamed(screen, 'Zkusit znovu')).toBeDefined();
  expect(buttonNamed(screen, SHARE)).toBeDefined();
});

it('otevřený z výsledku hledání nese pilulku „Hledání“', async () => {
  const { screen } = await open(serving, 'search');

  expect(textsOf(screen)).toContain('Hledání');
});

it('odmítnutí serveru při sdílení (422) ukáže jeho větu pod tlačítkem a nic se nesdílí', async () => {
  const { screen, links } = await open((request) => (request.path === LINKS_PATH ? { status: 422, body: { code: 'portal_link_expired', message: 'Odkaz by zákazníkovi už nic neukázal.' } } : { status: 200, body: story }));

  await tap(buttonNamed(screen, SHARE));
  await settle();

  expect(textsOf(screen)).toContain('Odkaz by zákazníkovi už nic neukázal.');
  expect(links.shared).toEqual([]);
});

it('Sdílet vydá odkaz k dokladu a předá ho systémovému sdílení', async () => {
  const { screen, server, links } = await open(serving);

  await tap(buttonNamed(screen, SHARE));
  await settle();

  const post = server.requests.find(({ method }) => method === 'POST');
  expect(post?.path).toBe(LINKS_PATH);
  expect(post?.body).toEqual({ record_id: DOCUMENT });
  expect(links.shared).toEqual([URL]);
});

it('když sdílení selže, řekne to věta pod tlačítkem a příběh zůstává', async () => {
  const { screen, links } = await open(serving);
  links.share = async () => Promise.reject(Object.assign(new Error('ERR_UNAVAILABLE'), { code: 'ERR_UNAVAILABLE' }));

  await tap(buttonNamed(screen, SHARE));
  await settle();

  expect(textsOf(screen)).toContain('Odkaz se nepodařilo nabídnout ke sdílení. Zkus to znovu.');
  expect(textsOf(screen)).toContain('Vystaveno');
});

it('příběh bez kroků to řekne větou', async () => {
  const { screen } = await open(() => ({ status: 200, body: { steps: [] } }));

  expect(textsOf(screen)).toContain('Zatím se s dokladem nic dalšího nestalo.');
});

it('když se příběh nenačte, řekne to větou a „Zkusit znovu“ čte znovu; PDF a Sdílet zůstávají, pečeť přijde s příběhem', async () => {
  let calls = 0;
  const { screen, server } = await open(() => (++calls === 1 ? 'network' : { status: 200, body: story }));

  expect(textsOf(screen)).not.toContain('Tohle se už nemění');
  expect(buttonNamed(screen, SHARE)).toBeDefined();
  await tap(buttonNamed(screen, 'Zkusit znovu'));
  await settle();

  expect(server.requests.filter(({ path }) => path === STORY_PATH)).toHaveLength(2);
  expect(textsOf(screen)).toContain('Vystaveno');
  expect(textsOf(screen)).toContain('Tohle se už nemění');
});

it('pilulka zpět vede do přihrádky Doklady téže firmy; jen jednou', async () => {
  const { screen } = await open(serving);

  await tap(buttonNamed(screen, BACK));
  await tap(buttonNamed(screen, BACK));

  expect(nativeSystem.navigations).toEqual([{ method: 'dismissTo', href: { pathname: '/(app)/companies/[company]/drawer/sections/[section]', params: { company: COMPANY, section: 'documents' } } }]);
});
