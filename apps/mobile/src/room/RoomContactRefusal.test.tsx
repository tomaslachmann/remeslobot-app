import { expect, it, vi } from 'vitest';
import type { TestInstance } from 'test-renderer';
import { contactRefusalTexts } from '@/people/contactRefusal/contactRefusalTexts';
import { defaultAssistant } from '@/ui/identity/assistant/assistantIdentity';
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

const NOTICE = 'Horáková nechce zprávy od Báry. Od tebe zpráva odejde.';
const refused = { ...room, person: room.person === null ? null : { ...room.person, contact_refused: true } };

/** Řádky upozornění, ke kterým se čtečka dostane, v pořadí, v jakém je čte. */
const heardNotices = (screen: TestInstance) => visibleToReaderOf(screen).filter((node) => node.type === 'Text' && node.children.includes(NOTICE));

it('znění upozornění je jedno, s krátkým jménem zákazníka (#1038)', () => {
  expect(contactRefusalTexts.notice('Horáková', defaultAssistant)).toBe(NOTICE);
  expect(contactRefusalTexts.refused('Horáková', defaultAssistant)).toBe('Horáková nechce zprávy od Báry.');
});

it('se zákazem kontaktu je v místnosti jediný proužek pod hlavičkou a čtečka ho přečte před tlačítkem Odeslat', async () => {
  serve({ shownRoom: refused });
  const screen = await open();

  const notices = heardNotices(screen);
  expect(notices).toHaveLength(1);
  const reading = visibleToReaderOf(screen);
  expect(reading.indexOf(notices[0] as TestInstance)).toBeLessThan(reading.indexOf(sendButton(screen) as TestInstance));
});

it('když psát nejde, proužek řekne jen stav, bez „Od tebe zpráva odejde“', async () => {
  serve({ shownRoom: { ...refused, channels: [] } });
  const screen = await open();

  expect(heardNotices(screen)).toEqual([]);
  expect(visibleToReaderOf(screen).filter((node) => node.type === 'Text' && node.children.includes(contactRefusalTexts.refused('Horáková', defaultAssistant)))).toHaveLength(1);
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
  expect(heardNotices(screen)).toHaveLength(1);
});

it('zákazník bez jména a bez krátkého jména: proužek ukáže identifikátor, a bez něj „Bez jména“', async () => {
  const unnamed = (identifier: string | null) => ({ ...room, person: room.person === null ? null : { ...room.person, name: null, short_name: null, identifier, contact_refused: true } });
  const shownFor = async (identifier: string | null) => {
    serve({ shownRoom: unnamed(identifier) });

    return visibleToReaderOf(await open()).filter((node) => node.type === 'Text' && node.children.some((child) => typeof child === 'string' && child.endsWith('nechce zprávy od Báry. Od tebe zpráva odejde.')));
  };

  expect((await shownFor('+420 777 123 456'))[0]?.children).toEqual(['+420 777 123 456 nechce zprávy od Báry. Od tebe zpráva odejde.']);
  expect((await shownFor(null))[0]?.children).toEqual(['Bez jména nechce zprávy od Báry. Od tebe zpráva odejde.']);
});
