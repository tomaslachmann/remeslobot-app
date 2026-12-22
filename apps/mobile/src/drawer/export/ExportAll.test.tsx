import { environmentManager, onlineManager, QueryClientProvider } from '@tanstack/react-query';
import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { networkFailure } from '@/api/rejection';
import { createQueryClient } from '@/query/createQueryClient';
import { COMPANY, settle } from '@/testSupport/conversationScreen';
import type { Recorded } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { nativeArchiveSharer } from './archive/nativeArchiveSharer';
import { provideServices } from '@/testSupport/servicesMock';
import { ExportAll } from './ExportAll';
import type { CompanyExport } from './exportSource';
import { exportTexts } from './exportTexts';
import { EXPORT_POLL_MS } from './useCompanyExport';

/** Disk telefonu pro `nativeArchiveSharer`: co se smazalo, co se stahuje a co se nabídlo ke sdílení. */
const disk = vi.hoisted(() => ({ deleted: 0, downloads: [] as (() => void)[], shared: 0 }));
vi.mock('expo-file-system', () => ({
  Paths: { cache: 'cache' },
  Directory: class {
    exists = true;
    delete = () => void disk.deleted++;
    create = () => undefined;
  },
  File: { downloadFileAsync: () => new Promise((resolve) => disk.downloads.push(() => resolve({ uri: 'file://export.zip' }))) },
}));
vi.mock('expo-sharing', () => ({ shareAsync: async () => void disk.shared++ }));
vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => resetNativeSystem());
afterEach(async () => {
  await unmountAll();
  vi.useRealTimers();
  environmentManager.setIsServer(() => true);
  onlineManager.setOnline(true);
});

const URL = 'http://api.test/api/companies/company-1/exports/export-1/archive?signature=abc';

const anExport = (state: CompanyExport['state'], missing = 0): CompanyExport => ({
  id: 'export-1',
  state,
  requested_at: '2026-12-22T10:00:00+01:00',
  expires_at: state === 'ready' ? '2026-12-23T10:00:00+01:00' : null,
  download_url: state === 'ready' ? URL : null,
  missing,
});

/** Falešný server exportu: čtení vrací `server.latest`, spuštění založí `preparing`. */
async function show(latest: CompanyExport | null = null, override?: (request: Recorded) => ReturnType<Parameters<typeof fakeServices>[0]> | undefined) {
  const state = { latest };
  const fakes = fakeServices((request) => {
    const own = override?.(request);
    if (own !== undefined) return own;
    if (request.method === 'POST') state.latest = anExport('preparing');

    return { status: 200, body: request.method === 'POST' ? state.latest : { latest: state.latest } };
  });
  provideServices(fakes.services);
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <ExportAll companyId={COMPANY} />
    </QueryClientProvider>,
  );
  await settle();
  const posts = () => fakes.server.requests.filter((request) => request.method === 'POST');

  return { ...fakes, screen, state, posts };
}

type Screen = Awaited<ReturnType<typeof show>>['screen'];
const press = async (screen: Screen, label = exportTexts.download) => {
  await tap(buttonNamed(screen, label));
  await settle();
};
const buttonState = (screen: Screen, label = exportTexts.download) => buttonNamed(screen, label)?.props.accessibilityState;

it('ťuknutí spustí export, karta řekne, že se připravuje, a druhé ťuknutí už nic nezaloží', async () => {
  const { screen, posts } = await show();

  await press(screen);
  await press(screen);

  expect(posts().map((request) => request.path)).toEqual([`/companies/${COMPANY}/exports`]);
  expect(textsOf(screen)).toContain(exportTexts.preparing);
  expect(buttonState(screen)).toMatchObject({ busy: true });
  expect(nativeSystem.announcements).toContain(exportTexts.preparing);
});

it('dvě ťuknutí těsně za sebou pošlou jediný požadavek', async () => {
  const { screen, posts } = await show();
  const button = buttonNamed(screen, exportTexts.download);

  await tap(button);
  await tap(button);
  await settle();

  expect(posts()).toHaveLength(1);
});

it('rozpracovaný export karta ukáže i po návratu a dočte se, že je hotový', async () => {
  // Jen opakované čtení (`refetchInterval`); `settle` a časové stropy běží dál.
  vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval'] });
  // Na Node by TanStack Query opakované čtení nespustil; v telefonu `window` je.
  environmentManager.setIsServer(() => false);
  const { screen, state, posts } = await show(anExport('preparing'));
  expect(textsOf(screen)).toContain(exportTexts.preparing);

  state.latest = anExport('ready');
  await act(async () => vi.advanceTimersByTime(EXPORT_POLL_MS));
  await settle();

  expect(textsOf(screen)).toContain(exportTexts.ready);
  expect(buttonState(screen)).toMatchObject({ busy: false });
  expect(posts()).toHaveLength(0);
});

it('hotový export stáhne s přihlášením a nabídne ke sdílení, nový nezakládá', async () => {
  const { screen, archives, posts, services } = await show(anExport('ready'));
  vi.spyOn(services.session, 'token').mockReturnValue('device-token');

  await press(screen);

  expect(archives.shared).toEqual([{ url: URL, headers: { Authorization: 'Bearer device-token' } }]);
  expect(posts()).toHaveLength(0);
});

it('hotový export s chybějícími věcmi řekne, kde je jejich seznam', async () => {
  const { screen } = await show(anExport('ready', 2));

  expect(textsOf(screen)).toContain(`${exportTexts.ready} ${exportTexts.missing}`);
});

it('export, který mezitím vypršel, se nestahuje a nabídne se připravit znovu', async () => {
  const { screen, state, archives, posts } = await show(anExport('ready'));
  state.latest = anExport('expired');

  await press(screen);
  expect(archives.shared).toEqual([]);
  expect(textsOf(screen)).toContain(exportTexts.expired);

  await press(screen, exportTexts.prepareAgain);
  expect(posts()).toHaveLength(1);
});

it('nepovedený export řekne proč a připraví se znovu', async () => {
  const { screen, posts } = await show(anExport('failed'));
  expect(textsOf(screen)).toContain(exportTexts.failed);

  await press(screen, exportTexts.prepareAgain);

  expect(posts()).toHaveLength(1);
  expect(textsOf(screen)).toContain(exportTexts.preparing);
});

it('nepovedené stažení nebo sdílení řekne českou větou, ne nativní chybou, a jde zkusit znovu', async () => {
  const { screen, archives } = await show(anExport('ready'));
  const share = archives.share;
  archives.share = async () => Promise.reject(Object.assign(new Error('UnableToDownload'), { code: 'ERR' }));

  await press(screen);
  expect(textsOf(screen)).toContain(exportTexts.downloadFailed);
  expect(textsOf(screen)).not.toContain('UnableToDownload');

  archives.share = share;
  await press(screen);
  expect(archives.shared).toHaveLength(1);
  expect(textsOf(screen)).not.toContain(exportTexts.downloadFailed);
});

it('bez sítě tlačítko nejde ťuknout, karta to řekne a nic se neodešle ani po připojení', async () => {
  const { screen, posts, archives } = await show();
  await act(async () => onlineManager.setOnline(false));

  await press(screen);
  expect(buttonState(screen)).toMatchObject({ disabled: true });
  expect(textsOf(screen)).toContain(exportTexts.offline);

  await act(async () => onlineManager.setOnline(true));
  await settle();
  expect(posts()).toHaveLength(0);
  expect(archives.shared).toEqual([]);
});

it('když se stav nepodaří přečíst, řekne proč, a „Zkusit znovu“ jen čte, export nezakládá', async () => {
  let down = true;
  const { screen, posts } = await show(anExport('ready'), () => (down ? 'network' : undefined));
  expect(textsOf(screen)).toContain(networkFailure.message);

  down = false;
  await press(screen, 'Zkusit znovu');

  expect(textsOf(screen)).toContain(exportTexts.ready);
  expect(posts()).toHaveLength(0);
});

it('dvě ťuknutí na hotový export ho stáhnou jednou', async () => {
  const { screen, archives } = await show(anExport('ready'));
  // Stažení ještě běží, když přijde druhé ťuknutí.
  let downloads = 0;
  archives.share = () => {
    downloads++;

    return new Promise<never>(() => undefined);
  };
  const button = buttonNamed(screen, exportTexts.download);

  await tap(button);
  await tap(button);
  await settle();

  expect(downloads).toBe(1);
});

it('chyba staršího stažení zmizí s přípravou nového exportu', async () => {
  const { screen, state, archives } = await show(anExport('ready'));
  archives.share = async () => {
    state.latest = anExport('expired');
    throw new Error('UnableToDownload');
  };

  await press(screen);
  await press(screen, exportTexts.prepareAgain);

  expect(textsOf(screen)).toContain(exportTexts.preparing);
  expect(textsOf(screen)).not.toContain(exportTexts.downloadFailed);
});

it('druhé stažení za běhu (návrat na obrazovku) se napojí na první a rozdělaný soubor nesmaže', async () => {
  const first = nativeArchiveSharer.share(URL, {});
  const second = nativeArchiveSharer.share(URL, {});
  expect(disk.downloads).toHaveLength(1);
  expect(disk.deleted).toBe(1);

  disk.downloads[0]?.();
  await Promise.all([first, second]);
  expect(disk.shared).toBe(1);

  // Po dokončení se stahuje znovu a odhlášení archiv smaže.
  const next = nativeArchiveSharer.share(URL, {});
  disk.downloads[1]?.();
  await next;
  nativeArchiveSharer.clear();
  expect(disk.downloads).toHaveLength(2);
  expect(disk.deleted).toBe(3);
});
