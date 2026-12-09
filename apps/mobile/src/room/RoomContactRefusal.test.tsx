import { expect, it, vi } from 'vitest';
import type { TestInstance } from 'test-renderer';
import { contactRefusalTexts } from '@/people/contactRefusal/contactRefusalTexts';
import { visibleToReaderOf } from '@/testSupport/renderNative';
import { openRoom as open, room, setUpRoomScreen } from '@/testSupport/roomScreen';
import { sendButton, serveWriting as serve, type, writeAndSend, writes } from '@/testSupport/roomWriting';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

setUpRoomScreen();

const NOTICE = 'Horáková nechce zprávy od Báry. Od tebe mu odejde.';
const refused = { ...room, person: room.person === null ? null : { ...room.person, contact_refused: true } };

/** Řádky upozornění, ke kterým se čtečka dostane, v pořadí, v jakém je čte. */
const heardNotices = (screen: TestInstance) => visibleToReaderOf(screen).filter((node) => node.type === 'Text' && node.children.includes(NOTICE));

it('znění upozornění je jedno, s krátkým jménem zákazníka (#1038)', () => {
  expect(contactRefusalTexts.notice('Horáková')).toBe(NOTICE);
});

it('se zákazem kontaktu je řádek pod hlavičkou místnosti i nad psaním a čtečka oba přečte', async () => {
  serve({ shownRoom: refused });
  const screen = await open();

  const notices = heardNotices(screen);
  expect(notices).toHaveLength(2);
  // Upozornění nad psaním čtečka přečte dřív než pole a tlačítko Odeslat.
  const reading = visibleToReaderOf(screen);
  expect(reading.indexOf(notices[1] as TestInstance)).toBeLessThan(reading.indexOf(sendButton(screen) as TestInstance));
});

it('bez zákazu řádek upozornění nikde není', async () => {
  serve();
  const screen = await open();

  expect(heardNotices(screen)).toEqual([]);
});

it('se zákazem zpráva od řemeslníka odejde: odeslání nic neblokuje a na nic se neptá', async () => {
  const server = serve({ shownRoom: refused });
  const screen = await open();
  await type(screen, 'Dobrý den, v sobotu jsem tam v 8.');

  expect(sendButton(screen)?.props.disabled).toBe(false);
  await writeAndSend(screen, 'Dobrý den, v sobotu jsem tam v 8.');

  expect(writes(server).map((request) => request.body)).toEqual([{ text: 'Dobrý den, v sobotu jsem tam v 8.', channel: 'sms' }]);
  expect(heardNotices(screen)).toHaveLength(2);
});
