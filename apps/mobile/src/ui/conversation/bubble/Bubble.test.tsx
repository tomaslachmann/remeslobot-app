import type { ReactElement } from 'react';
import { afterEach, expect, it, vi } from 'vitest';
import { readableOf, renderNative, textsOf, unmountAll } from '../../../testSupport/renderNative';
import { AssistantSentence } from '../assistantSentence/AssistantSentence';
import { Bubble } from './Bubble';

vi.mock('react-native', async () => (await import('../../../testSupport/nativeMock')).reactNativeMock);
vi.mock('../../icon/Icon', async () => (await import('../../../testSupport/nativeMock')).iconMock);

afterEach(unmountAll);

const readerHears = async (element: ReactElement) => readableOf(await renderNative(element)).map((node) => node.props.accessibilityLabel);

it.each([
  ['zákazníka jeho jménem', <Bubble kind="customer" name="Jana Horáková" personId="0192f0c1-7a3e-7000-8000-000000000003" text="Šlo by to i v chodbě?" />, 'Jana Horáková: Šlo by to i v chodbě?'],
  ['Báru jako AI za tebe', <Bubble kind="assistant" assistantName="Bára" text="Ano, pan Hájek doměří." />, 'Bára, AI za tebe: Ano, pan Hájek doměří.'],
  ['tebe osobně v místnosti', <Bubble kind="tradesman" text="V sobotu se stavím." />, 'Ty osobně: V sobotu se stavím.'],
  ['tebe ve zprávě Báře', <Bubble kind="toAssistant" text="Vystav." />, 'Ty: Vystav.'],
])('čtečka přečte bublinu jako jeden celek a řekne, že mluví %s', async (_who, bubble, heard) => {
  expect(await readerHears(bubble)).toEqual([heard]);
});

it('zpráva hlasem ukáže nad bublinou „hlasem“ s délkou nahrávky a čtečka to řekne taky', async () => {
  const bubble = <Bubble kind="toAssistant" text="Pošli Dvořákovi, že můžu od prvního." voice={{ seconds: 6 }} />;

  expect(textsOf(await renderNative(bubble))).toEqual(['hlasem · 0:06', 'Pošli Dvořákovi, že můžu od prvního.']);
  expect(await readerHears(bubble)).toEqual(['Ty, hlasem 0:06: Pošli Dvořákovi, že můžu od prvního.']);
});

it('čtečka u věty Báry řekne, že mluví Bára', async () => {
  expect(await readerHears(<AssistantSentence assistantName="Bára" text="Dvořák nabídku bere. Mám mu nabídnout první týden?" />)).toEqual([
    'Bára: Dvořák nabídku bere. Mám mu nabídnout první týden?',
  ]);
});
