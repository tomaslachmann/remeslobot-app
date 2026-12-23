import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { byType, renderNative, unmountAll } from '@/testSupport/renderNative';
import { RoomComposer } from '@/room/composer/RoomComposer';
import type { ComposerState } from '@/room/composer/useRoomComposer';
import type { Room } from '@/room/history/roomSource';
import { AskBar } from '@/ui/bar/AskBar';
import { Button } from '@/ui/controls/button/Button';
import { Segment } from '@/ui/controls/segment/Segment';
import { ConversationHeader } from '@/ui/headers/conversation/ConversationHeader';
import { DetailHeader } from '@/ui/headers/detail/DetailHeader';
import { PageHeader } from '@/ui/headers/page/PageHeader';
import { RoomHeader } from '@/ui/headers/room/RoomHeader';
import { Badge } from '@/ui/status/badge/Badge';
import { InfoStrip } from '@/ui/status/strip/InfoStrip';
import { AmountText } from '@/ui/text/AmountText';
import { CHROME_MAX_FONT_SCALE } from './useLargeText';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

beforeEach(resetNativeSystem);
afterEach(unmountAll);

const back = { label: 'Zpět k Báře', onPress: () => undefined };
const person = { personId: '0192f0c1-7a3e-7000-8000-000000000003', name: 'Jana Horáková', initial: 'H', initials: 'JH' };

const composer = { text: '', signOff: 'Petr', offered: ['sms'], channel: 'sms', sending: false, canSend: false, failure: 'Neodešlo.' } as unknown as ComposerState;

const chrome = {
  'skládání zprávy v místnosti': <RoomComposer room={{} as Room} composer={composer} />,
  'proužek': <InfoStrip kind="info" message="Nejsi online." action={{ label: 'Ukončit', onPress: () => undefined }} />,
  'tlačítko': <Button label="Uložit" onPress={() => undefined} />,
  'hlavička místnosti': <RoomHeader back={back} person={person} context="Místnost" />,
  'hlavička rozhovoru': <ConversationHeader baraState="silent" action={{ kind: 'drawer', label: 'Šuplík', onPress: () => undefined }} />,
  'hlavička stránky': <PageHeader title="Zakázky" back={back} />,
  'hlavička detailu': <DetailHeader person={person} context="Zákazník" actions={[]} />,
  'odznak': <Badge kind="waitingForYou" />,
  'segment': <Segment label="Jak" options={[{ value: 'text', label: 'Textem' }]} value={null} onChange={() => undefined} />,
};

it.each(Object.entries(chrome))('%s: žádný text ani pole neroste nad strop ovládání', async (_name, element) => {
  const screen = await renderNative(element);
  // Iniciály v avataru písmo se systémem nezvětšují vůbec.
  const texts = byType(screen, 'Text').filter((node) => node.props.allowFontScaling !== false);

  expect(texts.length).toBeGreaterThan(0);
  expect([...texts, ...byType(screen, 'TextInput')].map((node) => node.props.maxFontSizeMultiplier)).toEqual(
    [...texts, ...byType(screen, 'TextInput')].map(() => CHROME_MAX_FONT_SCALE),
  );
});

it.each([
  ['conversation', '', CHROME_MAX_FONT_SCALE],
  ['search', '', 1],
  ['search', 'Kolik dluží', CHROME_MAX_FONT_SCALE],
] as const)('pole lišty %s s textem „%s“ roste nejvýš %s×', async (kind, text, scale) => {
  const screen = await renderNative(<AskBar kind={kind} text={text} onChangeText={() => undefined} onSend={() => undefined} onMicrophonePress={() => undefined} onCancelRecording={() => undefined} onLockRecording={() => undefined} />);

  expect(byType(screen, 'TextInput').map((node) => node.props.maxFontSizeMultiplier)).toEqual([scale]);
});

it('částka se neláme: jeden řádek a zmenšení písma místo zalomení', async () => {
  const screen = await renderNative(<AmountText>7 000 Kč</AmountText>);

  expect(byType(screen, 'Text').map((node) => [node.props.numberOfLines, node.props.adjustsFontSizeToFit])).toEqual([[1, true]]);
});
