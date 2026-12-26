import type { ReactElement } from 'react';
import type { TestInstance } from 'test-renderer';
import { afterEach, expect, it, vi } from 'vitest';
import { byType, readableOf, renderNative, textsOf, unmountAll } from '@/testSupport/renderNative';
import { AssistantSentence } from '@/ui/conversation/assistantSentence/AssistantSentence';
import { Bubble } from './Bubble';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

afterEach(unmountAll);

const horakova = { name: 'Jana Horáková', personId: '0192f0c1-7a3e-7000-8000-000000000003' };

const readerHears = async (element: ReactElement) => readableOf(await renderNative(element)).map((node) => node.props.accessibilityLabel);

/** Co bublina ukáže: popisek (kusy textu spojené mezerou), ikony v něm a text zprávy. */
const shownBy = async (element: ReactElement) => {
  const bubble: TestInstance = await renderNative(element);
  const texts = textsOf(bubble);

  return { label: texts.slice(0, -1).join(' '), icons: byType(bubble, 'Icon').map((icon) => icon.props.name), text: texts.at(-1) };
};

it.each([
  ['zákazníka jeho jménem', <Bubble kind="customer" {...horakova} channel="sms" time="11:40" text="Šlo by to i v chodbě?" />, 'Jana Horáková, SMS, 11:40: Šlo by to i v chodbě?'],
  ['Báru jako AI za tebe', <Bubble kind="assistant" assistantName="Bára" time="11:41" text="Ano, pan Hájek doměří." />, 'Bára, AI za tebe, 11:41: Ano, pan Hájek doměří.'],
  ['tebe osobně v místnosti', <Bubble kind="tradesman" time="11:52" text="V sobotu se stavím." />, 'Ty osobně, 11:52: V sobotu se stavím.'],
  ['tebe ve zprávě Báře', <Bubble kind="toAssistant" text="Vystav." />, 'Ty: Vystav.'],
])('čtečka přečte bublinu jako jeden celek a řekne, že mluví %s', async (_who, bubble, heard) => {
  expect(await readerHears(bubble)).toEqual([heard]);
});

it.each([
  ['zákazníka jeho jménem a časem', <Bubble kind="customer" {...horakova} time="11:40" text="Šlo by to i v chodbě?" />, 'Jana Horáková · 11:40'],
  ['Báru vždy jako AI', <Bubble kind="assistant" assistantName="Jitka" time="11:41" text="Ano, pan Hájek doměří." />, 'Jitka · AI za tebe · 11:41'],
  ['tebe jako „Ty osobně“', <Bubble kind="tradesman" time="11:52" text="V sobotu se stavím." />, 'Ty osobně · 11:52'],
])('bublina v místnosti nad sebou podepíše %s', async (_who, bubble, label) => {
  expect((await shownBy(bubble)).label).toBe(label);
});

it.each([
  ['storefront', 'výloha', 'storefront'],
  ['sms', 'SMS', 'chatText'],
  ['email', 'e-mail', 'email'],
  ['phone', 'telefon', 'phone'],
  ['share', 'sdílení', 'shareNetwork'],
  ['portal', 'portál', 'browser'],
] as const)('kanál %s ukáže popisek se slovem „%s“ a ikonou, čtečka ho přečte', async (channel, word, icon) => {
  const bubble = <Bubble kind="customer" {...horakova} channel={channel} time="út 9:38" text="Šlo by to i v chodbě?" />;

  expect(await shownBy(bubble)).toEqual({ label: `Jana Horáková · ${word} · út 9:38`, icons: [icon], text: 'Šlo by to i v chodbě?' });
  expect(await readerHears(bubble)).toEqual([`Jana Horáková, ${word}, út 9:38: Šlo by to i v chodbě?`]);
});

it('ikona kanálu drží se svým slovem, při velkém písmu se nezalomí zvlášť', async () => {
  const bubble = await renderNative(<Bubble kind="customer" {...horakova} channel="phone" time="11:40" text="Šlo by to i v chodbě?" />);
  const [icon] = byType(bubble, 'Icon');

  expect(textsOf(icon!.parent!)).toEqual(['telefon']);
  expect(icon!.parent).toMatchObject({ props: { style: { flexDirection: 'row' } } });
});

it('tvoje zpráva Báře v rozhovoru popisek nemá', async () => {
  expect(await shownBy(<Bubble kind="toAssistant" text="Vystav." />)).toEqual({ label: '', icons: [], text: 'Vystav.' });
});

it('zpráva hlasem ukáže nad bublinou „hlasem“ s délkou nahrávky a čtečka to řekne taky', async () => {
  const bubble = <Bubble kind="toAssistant" text="Pošli Dvořákovi, že můžu od prvního." voice={{ seconds: 6 }} />;

  expect(textsOf(await renderNative(bubble))).toEqual(['hlasem · 0:06', 'Pošli Dvořákovi, že můžu od prvního.']);
  expect(await readerHears(bubble)).toEqual(['Ty, hlasem 0:06: Pošli Dvořákovi, že můžu od prvního.']);
});

it('zpráva hlasem bez délky ukáže a přečte jen „hlasem“', async () => {
  const bubble = <Bubble kind="toAssistant" text="Vystav." voice={{}} />;

  expect(textsOf(await renderNative(bubble))).toEqual(['hlasem', 'Vystav.']);
  expect(await readerHears(bubble)).toEqual(['Ty, hlasem: Vystav.']);
});

it('čtečka u věty Báry řekne, že mluví Bára', async () => {
  expect(await readerHears(<AssistantSentence assistantName="Bára" text="Dvořák nabídku bere. Mám mu nabídnout první týden?" />)).toEqual([
    'Bára: Dvořák nabídku bere. Mám mu nabídnout první týden?',
  ]);
});
