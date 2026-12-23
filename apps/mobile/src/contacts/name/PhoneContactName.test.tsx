import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { installNativeProbe } from '@/access/nativeAccess';
import type { AccessGrant } from '@/account/accessGrants/kinds/accessKind';
import { allGiven, nothingGiven } from '@/account/accessGrants/accessFixtures';
import type { ProposalOf } from '@/conversation/proposals/proposalModule';
import { base } from '@/conversation/proposals/stories/proposalSamples';
import { COMPANY, open, page, settle } from '@/testSupport/conversationScreen';
import { me } from '@/testSupport/fakeServer';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { textsOf, unmountAll } from '@/testSupport/renderNative';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

/* Jméno k číslu na kartě „Je to zákazník?“ (#238): dohledá ho telefon ve svých kontaktech, server ho nedostane. */

type Contact = { fullName: string | null; company: string | null; phones: { number: string }[] };
const phone = vi.hoisted(() => ({ contacts: [] as unknown[], allowed: true, read: 0 }));
vi.mock('expo-contacts', () => ({
  getPermissionsAsync: async () => ({ granted: phone.allowed }),
  ContactField: { FULL_NAME: 'fullName', COMPANY: 'company', PHONES: 'phones' },
  Contact: {
    getAllDetails: async () => {
      phone.read++;

      return phone.contacts;
    },
  },
}));

const card: ProposalOf<'question'> = { ...base, id: 'p-contact', type: 'question', payload: { kind: 'phone_contact', phone: '+420602111222' }, answer_options: [{ option: 'customer' }, { option: 'private' }], free_text_field: null };
const contact = (number: string, fullName: string | null, company: string | null = null): Contact => ({ fullName, company, phones: [{ number }] });

beforeEach(() => {
  resetNativeSystem();
  installNativeProbe(() => true);
  Object.assign(phone, { contacts: [contact('603 111 222', 'Petr Cizí'), contact('602 111 222', 'Jana Ze Stavebnin')], allowed: true, read: 0 });
});
afterEach(async () => {
  installNativeProbe(() => false);
  await unmountAll();
});

async function showCard(grants: AccessGrant[] = allGiven) {
  const { screen, server, services } = await open(
    ({ path }) => ({ status: 200, body: path === '/me' ? me : path === `/companies/${COMPANY}/access-grants` ? { grants } : path.endsWith('/entries') ? { entries: [] } : page([]) }),
    () => ({ status: 200, body: { proposals: [card] } }),
  );
  await act(async () => services.session.signedIn('t-1'));
  await settle();
  await settle();

  return { texts: textsOf(screen), sent: JSON.stringify(server.requests) };
}

it('karta ukáže jméno z kontaktů pod větou a jméno z telefonu neodejde', async () => {
  const { texts, sent } = await showCard();

  expect(texts).toContain('Jana Ze Stavebnin');
  expect(texts).not.toContain('Petr Cizí');
  expect(texts).toContain('Je to zákazník');
  expect(sent).not.toContain('Stavebnin');
});

it('kontakt bez jména ukáže firmu, a když nemá ani tu, karta stojí na čísle', async () => {
  phone.contacts = [contact('+420 602 111 222', ' ', 'Stavebniny Kladno')];
  expect((await showCard()).texts).toContain('Stavebniny Kladno');

  await unmountAll();
  phone.contacts = [contact('+420 602 111 222', null)];
  expect((await showCard()).texts).toContain('Je to zákazník');
});

it('s vypnutým přístupem kontakty nečte a bez oprávnění telefonu jméno neukáže', async () => {
  expect((await showCard(nothingGiven)).texts).not.toContain('Jana Ze Stavebnin');
  expect(phone.read).toBe(0);

  await unmountAll();
  phone.allowed = false;
  expect((await showCard()).texts).not.toContain('Jana Ze Stavebnin');
  expect(phone.read).toBe(0);
});
