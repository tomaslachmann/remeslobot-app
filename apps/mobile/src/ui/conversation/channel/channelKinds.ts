import type { ChannelKind } from './channelKind';
import { emailChannel } from './kinds/email/emailChannel';
import { phoneChannel } from './kinds/phone/phoneChannel';
import { portalChannel } from './kinds/portal/portalChannel';
import { shareChannel } from './kinds/share/shareChannel';
import { smsChannel } from './kinds/sms/smsChannel';
import { storefrontChannel } from './kinds/storefront/storefrontChannel';

/** Kanály v popisku zprávy. Nový kanál přidá vlastní modul a záznam tady. */
export const channelKinds = {
  storefront: storefrontChannel,
  sms: smsChannel,
  email: emailChannel,
  phone: phoneChannel,
  share: shareChannel,
  portal: portalChannel,
} as const satisfies Record<string, ChannelKind>;

export type ChannelName = keyof typeof channelKinds;

/**
 * Kanál podle jména z API (`room_messages.channel`), nebo `undefined`, když ho registr ještě
 * nezná (nový kanál v API dřív než v aplikaci): zpráva se pak ukáže bez kanálu, nic nespadne.
 */
export function channelNamed(name: string): ChannelName | undefined {
  return isChannelName(name) ? name : undefined;
}

const isChannelName = (name: string): name is ChannelName => Object.hasOwn(channelKinds, name);
