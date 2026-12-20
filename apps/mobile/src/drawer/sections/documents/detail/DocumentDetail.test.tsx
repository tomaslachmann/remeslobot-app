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
const INVOICE_PATH = `/companies/${COMPANY}/drawer/records/invoices/${DOCUMENT}`;
const LINKS_PATH = `/companies/${COMPANY}/portal-links`;
const URL = 'https://portal.example/p/abc123';
const SHARE = 'Sdílet odkaz';
const BACK = 'Zpět na doklady';

const invoice = {
  address: `invoices/${DOCUMENT}`,
  number: '2026000042',
  buyer: 'Jan Svoboda',
  issue_date: '2026-10-29',
  due_date: '2026-11-12',
  payable_hellers: 1513000,
  outstanding_hellers: 513000,
  currency: 'CZK',
  vat_payer: true,
  billing_state: 'payable',
  job: null,
  customer: 'people/p-1',
};

const step = (kind: string, at: string) => ({ kind, at, channel: null, document_id: null });
const story = { steps: [step('issued', '2026-10-29T15:07:00+01:00'), step('sent', '2026-10-29T15:12:00+01:00'), step('opened', '2025-12-30T10:00:00+01:00'), step('something_new', '2026-11-02T09:12:00+01:00')] };

type Reply = { status: number; body?: unknown } | 'network';

async function open(reply: (request: Recorded) => Reply | Promise<Reply>, origin?: 'search' | 'money' | 'job') {
  const fake = fakeServices(reply);
  provideServices(fake.services);
  const client = createQueryClient();
  const screen = await renderNative(
    <QueryClientProvider client={client}>
      <DocumentDetailScreen companyId={COMPANY} documentId={DOCUMENT} origin={origin} />
    </QueryClientProvider>,
  );
  await settle();

  return { ...fake, screen, client };
}

const serving = (request: Recorded): Reply => {
  if (request.path === LINKS_PATH) return { status: 200, body: { url: URL } };

  return { status: 200, body: request.path === INVOICE_PATH ? invoice : story };
};

it('čte fakturu i příběh a ukáže hlavičku (stav, číslo, odběratel, částky, splatnost), pečeť a kroky odshora nejnovější s dnem a časem; neznámý krok vynechá', async () => {
  const { screen, server } = await open(serving);

  expect(server.requests.map(({ method, path }) => [method, path]).sort()).toEqual([['GET', STORY_PATH], ['GET', INVOICE_PATH]]);
  expect(textsOf(screen)).toEqual([
    'Doklady',
    'Čeká',
    'Faktura 2026000042',
    'Jan Svoboda · 15 130 Kč · zbývá 5 130 Kč · splatnost 12. 11.',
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

it('dokud se faktura nenačetla, je nadpis „Doklad“ bez částek, bez pečeti, PDF i Sdílet', async () => {
  const { screen } = await open(() => new Promise<Reply>(() => undefined));

  expect(textsOf(screen)).not.toContain('Tohle se už nemění');
  expect(textsOf(screen)).toContain('Doklad');
  expect(textsOf(screen)).not.toContain('Faktura 2026000042');
  expect(buttonNamed(screen, SHARE)).toBeUndefined();
  expect(buttonNamed(screen, 'Otevřít PDF')).toBeUndefined();
});

it('neexistující nebo cizí doklad (404): věta serveru pro celý doklad bez „Zkusit znovu“ (opakování nepomůže); bez pečeti, příběhu, PDF i Sdílet', async () => {
  const { screen } = await open(() => ({ status: 404, body: { message: 'Tohle jsem nenašla.' } }));

  expect(textsOf(screen)).not.toContain('Tohle se už nemění');
  expect(textsOf(screen)).toContain('Tohle jsem nenašla.');
  expect(textsOf(screen)).not.toContain('Příběh dokladu');
  expect(buttonNamed(screen, 'Zkusit znovu')).toBeUndefined();
  expect(buttonNamed(screen, SHARE)).toBeUndefined();
  expect(buttonNamed(screen, 'Otevřít PDF')).toBeUndefined();
});

it('otevřený z výsledku hledání nese pilulku „Hledání“', async () => {
  const { screen } = await open(serving, 'search');

  expect(textsOf(screen)).toContain('Hledání');
});

it('otevřený z přihrádky Peníze vede pilulkou zpátky do Peněz, ne na doklady', async () => {
  const { screen } = await open(serving, 'money');

  expect(buttonNamed(screen, 'Zpět na peníze')).toBeDefined();
  expect(buttonNamed(screen, BACK)).toBeUndefined();
});

it('faktura otevřená ze zakázky vede pilulkou zpátky na zakázku (o krok zpět), ne na doklady; jen jednou', async () => {
  const { screen } = await open(serving, 'job');

  await tap(buttonNamed(screen, 'Zpět na zakázku'));
  await tap(buttonNamed(screen, 'Zpět na zakázku'));

  expect(buttonNamed(screen, BACK)).toBeUndefined();
  expect(nativeSystem.navigations).toEqual([{ method: 'back' }]);
});

it('odmítnutí serveru při sdílení (422) ukáže jeho větu pod tlačítkem a nic se nesdílí', async () => {
  const { screen, links } = await open((request) => (request.path === LINKS_PATH ? { status: 422, body: { code: 'portal_link_expired', message: 'Odkaz by zákazníkovi už nic neukázal.' } } : serving(request)));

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
  const { screen } = await open((request) => (request.path === STORY_PATH ? { status: 200, body: { steps: [] } } : serving(request)));

  expect(textsOf(screen)).toContain('Zatím se s dokladem nic dalšího nestalo.');
});

it('když se příběh nenačte, řekne to větou a „Zkusit znovu“ čte znovu; PDF a Sdílet zůstávají, pečeť přijde s příběhem', async () => {
  let calls = 0;
  const { screen, server } = await open((request) => (++calls === 1 ? 'network' : serving(request)));

  expect(textsOf(screen)).toContain('Tohle se už nemění');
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

it('zaplacená faktura s přeplatkem a bez odběratele a splatnosti říká jen to, co má', async () => {
  const { screen } = await open((request) => (request.path === INVOICE_PATH ? { status: 200, body: { ...invoice, buyer: null, due_date: null, billing_state: 'paid', outstanding_hellers: -20000 } } : serving(request)));

  expect(textsOf(screen)).toContain('Zaplaceno');
  expect(textsOf(screen)).toContain('15 130 Kč · přeplatek 200 Kč');
});

it('odmítnutí čtení faktury 422 `records_owner_only` řekne větu serveru a PDF i Sdílet se neukážou', async () => {
  const { screen } = await open((request) => (request.path === INVOICE_PATH ? { status: 422, body: { code: 'records_owner_only', message: 'Finance vidí jen vlastník firmy.' } } : serving(request)));

  expect(textsOf(screen)).toContain('Finance vidí jen vlastník firmy.');
  expect(buttonNamed(screen, SHARE)).toBeUndefined();
  expect(buttonNamed(screen, 'Zkusit znovu')).toBeUndefined();
});

it('obnovení čtení dokladu neztratí větu o selhání sdílení (Sdílet se neodmontuje)', async () => {
  const { screen, client } = await open((request) => (request.path === LINKS_PATH ? { status: 422, body: { code: 'portal_link_expired', message: 'Odkaz by zákazníkovi už nic neukázal.' } } : serving(request)));

  await tap(buttonNamed(screen, SHARE));
  await settle();
  await client.invalidateQueries();
  await settle();

  expect(textsOf(screen)).toContain('Odkaz by zákazníkovi už nic neukázal.');
});
