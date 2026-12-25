import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { apiBaseUrl } from '@/api/baseUrl';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byType, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import { memoryRecords } from '../../../../../records/memories/memoryFixtures';
import { costRow } from '../balanceFixtures';
import { CostsList } from '../JobCosts';
import { receiptPhotoTexts } from './receiptPhoto';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => resetNativeSystem());
afterEach(async () => unmountAll());

const COMPANY = 'company-1';
const LABEL = /^Vinyl, s fotkou účtenky/;

async function open(handler: Parameters<typeof fakeServices>[0], rows = [costRow(0, 'Vinyl', 2_100_000, 'complete')]) {
  const fake = fakeServices(handler);
  fake.server.setToken('device-token');
  fake.services.session.token = () => 'device-token';
  provideServices(fake.services);
  const screen = await renderNative(<CostsList companyId={COMPANY} costs={memoryRecords(rows)} />);

  return { ...fake, screen };
}

const photo = () => ({ status: 200, text: 'png', headers: { 'Content-Type': 'image/png' } });
const thumbnails = (screen: Awaited<ReturnType<typeof open>>['screen']) => byType(screen, 'Image');
const fire = async (screen: Awaited<ReturnType<typeof open>>['screen'], event: 'onLoad' | 'onError') => act(async () => thumbnails(screen)[0]?.props[event]());

it('náklad bez účtenky miniaturu nemá a ťuknout na něj nejde', async () => {
  const { screen } = await open(photo, [costRow(1, 'Lepidlo', 100_000, 'missing_receipt')]);

  expect(thumbnails(screen)).toEqual([]);
  expect(buttonNamed(screen, /Lepidlo/)).toBeUndefined();
});

it('miniatura čte soubor nákladu s tokenem a při načítání ukazuje kolečko', async () => {
  const { screen } = await open(photo);

  expect(thumbnails(screen)[0]?.props.source).toEqual({ uri: `${apiBaseUrl}/companies/${COMPANY}/files/file-0`, headers: { Authorization: 'Bearer device-token' } });
  expect(byType(screen, 'ActivityIndicator')).toHaveLength(1);

  await fire(screen, 'onLoad');

  expect(byType(screen, 'ActivityIndicator')).toEqual([]);
});

it('ťuknutí stáhne celou fotku autorizovaně a otevře ji pod příponou podle jejího typu', async () => {
  const { screen, server, pdfs } = await open(photo);
  const button = buttonNamed(screen, LABEL);
  expect(button?.props.accessibilityHint).toBe(receiptPhotoTexts.openHint);

  await tap(button);

  expect(server.requests.map((request) => [request.method, request.path])).toEqual([['GET', `/companies/${COMPANY}/files/file-0`]]);
  expect(server.requests[0]?.headers.get('Authorization')).toBe('Bearer device-token');
  expect(pdfs.shown.map((shown) => shown.fileName)).toEqual(['file-0.png']);
});

it('nenačtená miniatura to řekne v řádku i čtečce a ťuknutí ji zkusí znovu', async () => {
  const { screen } = await open(photo);

  await fire(screen, 'onError');

  expect(textsOf(screen)).toContain(receiptPhotoTexts.failed);
  expect(buttonNamed(screen, LABEL)?.props.accessibilityLabel).toContain(receiptPhotoTexts.failed);

  await tap(buttonNamed(screen, LABEL));

  expect(thumbnails(screen)).toHaveLength(1);
  expect(textsOf(screen)).not.toContain(receiptPhotoTexts.failed);
});

it('soubor, který už není (404), řekne větu o nenačtené fotce a nic neotevře', async () => {
  const { screen, pdfs } = await open(() => ({ status: 404, body: { message: 'Not found.' } }));

  await tap(buttonNamed(screen, LABEL));

  expect(textsOf(screen)).toContain(receiptPhotoTexts.failed);
  expect(nativeSystem.announcements).toContain(receiptPhotoTexts.failed);
  expect(pdfs.shown).toEqual([]);
});
