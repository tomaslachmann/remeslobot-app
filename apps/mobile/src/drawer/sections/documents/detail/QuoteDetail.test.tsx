import { onlineManager, QueryClientProvider } from '@tanstack/react-query';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { createQueryClient } from '@/query/createQueryClient';
import { COMPANY, settle } from '@/testSupport/conversationScreen';
import type { Recorded } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, renderNative, tap, textsOf as rawTextsOf, unmountAll } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import { QuoteDetailScreen } from './QuoteDetailScreen';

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

const QUOTE = '0192f0c1-7a3e-7000-8000-0000000000e1';
const QUOTE_PATH = `/companies/${COMPANY}/drawer/records/quotes/${QUOTE}`;
const LINKS_PATH = `/companies/${COMPANY}/portal-links`;
const SHARE = 'Sdílet odkaz';

const quote = {
  address: `quotes/${QUOTE}`,
  state: 'sent',
  lapsed: false,
  job: 'jobs/j1',
  job_title: 'Pokládka vinylu',
  customer: 'people/p1',
  customer_name: 'Dvořák',
  revision_no: 2,
  sent_at: '2026-11-03T10:00:00+01:00',
  has_unsent_changes: false,
  accepted_at: null,
  decline_customer_words: null,
  valid_until: '2026-12-03',
  revisions: [
    { revision_no: 1, sent_at: '2026-10-29T09:00:00+01:00', accepted: false, payable_hellers: 2200000, currency: 'CZK', pdf_revision_id: 'revision-1' },
    { revision_no: 2, sent_at: '2026-11-03T10:00:00+01:00', accepted: false, payable_hellers: 2420000, currency: 'CZK', pdf_revision_id: 'revision-2' },
  ],
  story: [
    { kind: 'created', at: '2026-10-29T08:30:00+01:00', revision_no: 1, by: 'tradesman' },
    { kind: 'sent', at: '2026-10-29T09:00:00+01:00', revision_no: 1, by: 'tradesman' },
    { kind: 'edited', at: '2026-11-02T14:00:00+01:00', revision_no: 2, by: 'tradesman' },
    { kind: 'sent', at: '2026-11-03T10:00:00+01:00', revision_no: 2, by: 'tradesman' },
    { kind: 'something_new', at: '2026-11-04T10:00:00+01:00', revision_no: null, by: 'system' },
  ],
};

/** Texty obrazovky s nedělitelnými mezerami (částky, data) jako obyčejnými, ať test čte, co čte člověk. */
const textsOf = (screen: Parameters<typeof rawTextsOf>[0]) => rawTextsOf(screen).map((text) => text.replaceAll('\u00a0', ' '));

type Reply = { status: number; body?: unknown; text?: string } | 'network';

async function open(reply: (request: Recorded) => Reply | Promise<Reply>, origin?: 'search' | 'money' | 'job') {
  const fake = fakeServices(reply);
  const client = createQueryClient();
  provideServices(fake.services);
  const screen = await renderNative(
    <QueryClientProvider client={client}>
      <QuoteDetailScreen companyId={COMPANY} quoteId={QUOTE} origin={origin} />
    </QueryClientProvider>,
  );
  await settle();

  return { ...fake, screen, client };
}

const serving =
  (patch: object = {}) =>
  (request: Recorded): Reply =>
    request.path === LINKS_PATH ? { status: 200, body: { url: 'https://portal.example/p/abc' } } : { status: 200, body: { ...quote, ...patch } };

it('čte nabídku podle ID a ukáže stav, zákazníka, částku zobrazené verze, platnost, všechny verze a příběh odshora nejnovější; neznámý krok vynechá', async () => {
  const { screen, server } = await open(serving());

  expect(server.requests.map(({ method, path }) => [method, path])).toEqual([['GET', QUOTE_PATH]]);
  expect(textsOf(screen)).toEqual([
    'Doklady',
    'Odeslána',
    'Nabídka: Pokládka vinylu',
    'Dvořák · 24 200 Kč · platí do 3. 12.',
    SHARE,
    'Verze nabídky',
    'Verze 1',
    '29. 10.',
    '22 000 Kč',
    'Otevřít PDF',
    'Verze 2',
    '3. 11. · zákazník vidí',
    '24 200 Kč',
    'Otevřít PDF',
    'Příběh nabídky',
    'Odeslána zákazníkovi',
    '3. 11. 10:00 · verze 2',
    'Nabídka upravena',
    '2. 11. 14:00 · verze 2',
    'Odeslána zákazníkovi',
    '29. 10. 9:00 · verze 1',
    'Nabídka založena',
    '29. 10. 8:30 · verze 1',
  ]);
});

it('dokud se nabídka nenačetla, je nadpis „Nabídka“ bez částek a bez Sdílet', async () => {
  const { screen } = await open(() => new Promise<Reply>(() => undefined));

  expect(textsOf(screen)).toContain('Nabídka');
  expect(buttonNamed(screen, SHARE)).toBeUndefined();
});

it('neexistující nebo cizí nabídka (404) řekne větu serveru bez „Zkusit znovu“ (opakování nepomůže), bez verzí a příběhu', async () => {
  const { screen } = await open(() => ({ status: 404, body: { message: 'Tohle jsem nenašla.' } }));

  expect(textsOf(screen)).toContain('Tohle jsem nenašla.');
  expect(textsOf(screen)).not.toContain('Verze nabídky');
  expect(buttonNamed(screen, 'Zkusit znovu')).toBeUndefined();
});

it('odmítnutí čtení 422 `records_owner_only` řekne větu serveru a Sdílet se neukáže', async () => {
  const { screen } = await open(() => ({ status: 422, body: { code: 'records_owner_only', message: 'Finance vidí jen vlastník firmy.' } }));

  expect(textsOf(screen)).toContain('Finance vidí jen vlastník firmy.');
  expect(buttonNamed(screen, SHARE)).toBeUndefined();
  expect(buttonNamed(screen, 'Zkusit znovu')).toBeUndefined();
});

it('koncept se nikomu neposlal, takže Sdílet nemá; neodeslaná úprava nad verzí se řekne větou', async () => {
  const { screen } = await open(serving({ state: 'draft', has_unsent_changes: true }));

  expect(textsOf(screen)).toContain('Koncept');
  expect(textsOf(screen)).toContain('Nad touhle verzí je neodeslaná úprava.');
  expect(buttonNamed(screen, SHARE)).toBeUndefined();
});

it('odeslané nabídce, které uplynula platnost, říká „Propadla“ a „platnost skončila“', async () => {
  const { screen } = await open(serving({ lapsed: true }));

  expect(textsOf(screen)).toContain('Propadla');
  expect(textsOf(screen)).toContain('Dvořák · 24 200 Kč · platnost skončila 3. 12.');
});

it('přijatá verze to říká, platnost se u přijaté nabídky neříká', async () => {
  const revisions = quote.revisions.map((revision) => ({ ...revision, accepted: revision.revision_no === 2 }));
  const { screen } = await open(serving({ state: 'accepted', accepted_at: '2026-11-05T10:00:00+01:00', revisions }));

  expect(textsOf(screen)).toContain('Přijata');
  expect(textsOf(screen)).toContain('3. 11. · přijata · zákazník vidí');
  expect(textsOf(screen)).toContain('Dvořák · 24 200 Kč');
});

it('odmítnutí zákazníkem ukáže jeho slova a krok příběhu; odmítnutí řemeslníkem říká neutrálně', async () => {
  const story = [...quote.story.slice(0, 4), { kind: 'declined', at: '2026-11-05T09:00:00+01:00', revision_no: 2, by: 'customer' }, { kind: 'declined', at: '2026-11-06T09:00:00+01:00', revision_no: null, by: 'tradesman' }];
  const { screen } = await open(serving({ state: 'declined', decline_customer_words: 'Je to moc drahé', story }));

  expect(textsOf(screen)).toContain('Odmítnuta');
  expect(textsOf(screen)).toContain('Zákazník napsal: „Je to moc drahé“');
  expect(textsOf(screen)).toContain('Zákazník nabídku odmítl');
  expect(textsOf(screen)).toContain('Nabídka odmítnuta');
});

it('verze bez částky říká jen své číslo; stav, který aplikace nezná, nemá odznak', async () => {
  const revisions = [{ revision_no: 2, sent_at: '2026-11-03T10:00:00+01:00', accepted: false, payable_hellers: null, currency: 'CZK', pdf_revision_id: null }];
  const { screen } = await open(serving({ state: 'something_new', revisions }));

  expect(textsOf(screen)).toContain('Verze 2');
  expect(textsOf(screen)).toContain('3. 11. · zákazník vidí');
  expect(textsOf(screen)).not.toContain('Odeslána');
});

it('otevře uložené PDF vybrané verze, i starší, a v telefonu ho ukáže', async () => {
  const { screen, server, pdfs } = await open((request) => (request.path.endsWith('/pdf') ? { status: 200, text: '%PDF-1.7 verze 1' } : serving()(request)));

  await tap(buttonNamed(screen, 'Otevřít PDF, Verze 1'));
  await settle();

  expect(server.requests.filter(({ path }) => path.endsWith('/pdf')).map(({ path }) => path)).toEqual([`/companies/${COMPANY}/quote-revisions/revision-1/pdf`]);
  expect(new TextDecoder().decode(pdfs.shown[0]?.bytes)).toBe('%PDF-1.7 verze 1');
});

it('verze bez hotového PDF tlačítko nemá', async () => {
  const revisions = quote.revisions.map((revision) => ({ ...revision, pdf_revision_id: revision.revision_no === 1 ? 'revision-1' : null }));
  const { screen } = await open(serving({ revisions }));

  expect(buttonNamed(screen, 'Otevřít PDF, Verze 1')).toBeDefined();
  expect(buttonNamed(screen, 'Otevřít PDF, Verze 2')).toBeUndefined();
});

it('Sdílet vydá odkaz k nabídce podle jejího ID', async () => {
  const { screen, server, links } = await open(serving());

  await tap(buttonNamed(screen, SHARE));
  await settle();

  expect(server.requests.find(({ method }) => method === 'POST')?.body).toEqual({ record_id: QUOTE });
  expect(links.shared).toEqual(['https://portal.example/p/abc']);
});

it('pilulka zpět vede do přihrádky Doklady téže firmy; jen jednou', async () => {
  const { screen } = await open(serving());

  await tap(buttonNamed(screen, 'Zpět na doklady'));
  await tap(buttonNamed(screen, 'Zpět na doklady'));

  expect(nativeSystem.navigations).toEqual([{ method: 'dismissTo', href: { pathname: '/(app)/companies/[company]/drawer/sections/[section]', params: { company: COMPANY, section: 'documents' } } }]);
});

it('nabídka otevřená ze zakázky vede pilulkou zpátky na zakázku (o krok zpět), ne na doklady; jen jednou', async () => {
  const { screen } = await open(serving(), 'job');

  await tap(buttonNamed(screen, 'Zpět na zakázku'));
  await tap(buttonNamed(screen, 'Zpět na zakázku'));

  expect(buttonNamed(screen, 'Zpět na doklady')).toBeUndefined();
  expect(nativeSystem.navigations).toEqual([{ method: 'back' }]);
});

it('otevřená z výsledku hledání nese pilulku „Hledání“', async () => {
  const { screen } = await open(serving(), 'search');

  expect(textsOf(screen)).toContain('Hledání');
});

it('verze nikdy neodeslaného konceptu se nevydává za to, co zákazník vidí', async () => {
  const revisions = [{ revision_no: 1, sent_at: null, accepted: false, payable_hellers: 2200000, currency: 'CZK' }];
  const { screen } = await open(serving({ state: 'draft', sent_at: null, revision_no: 1, revisions }));

  expect(textsOf(screen)).toContain('Verze 1');
  expect(textsOf(screen)).not.toContain('zákazník vidí');
});

it('obnovení čtení nabídky neztratí větu o selhání sdílení (Sdílet se neodmontuje)', async () => {
  const { screen, client } = await open((request) => (request.path === LINKS_PATH ? { status: 422, body: { code: 'portal_link_expired', message: 'Odkaz by zákazníkovi už nic neukázal.' } } : { status: 200, body: quote }));

  await tap(buttonNamed(screen, SHARE));
  await settle();
  await client.invalidateQueries();
  await settle();

  expect(textsOf(screen)).toContain('Odkaz by zákazníkovi už nic neukázal.');
});

it('výpadek sítě při čtení nabídky nabízí „Zkusit znovu“, opakování čte znovu', async () => {
  let calls = 0;
  const { screen, server } = await open((request) => (++calls === 1 ? 'network' : serving()(request)));

  await tap(buttonNamed(screen, 'Zkusit znovu'));
  await settle();

  expect(server.requests.filter(({ path }) => path === QUOTE_PATH)).toHaveLength(2);
  expect(textsOf(screen)).toContain('Verze nabídky');
});
