import type { ChannelKind } from './channelKind';
import { emailChannel } from './kinds/email/emailChannel';
import { phoneChannel } from './kinds/phone/phoneChannel';
import { portalChannel } from './kinds/portal/portalChannel';
import { shareChannel } from './kinds/share/shareChannel';
import { smsChannel } from './kinds/sms/smsChannel';
import { storefrontChannel } from './kinds/storefront/storefrontChannel';

/**
 * Registr kanálů v popisku zprávy: výloha a SMS z návrhu (17a–c), e-mail, telefon a sdílení
 * z historie místnosti (#183, zatím jen slovem), portál (#274, jen slovem). Nový kanál = nový modul a záznam tady, popisek
 * se podle kanálu nevětví.
 */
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
