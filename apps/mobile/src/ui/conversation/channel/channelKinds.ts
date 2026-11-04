import type { ChannelKind } from './channelKind';
import { emailChannel } from './kinds/email/emailChannel';
import { smsChannel } from './kinds/sms/smsChannel';
import { storefrontChannel } from './kinds/storefront/storefrontChannel';

/**
 * Registr kanálů v popisku zprávy: výloha a SMS z návrhu (17a–c) a e-mail z historie místnosti
 * (#183, zatím bez ikony). Nový kanál = nový modul a záznam tady, popisek se podle kanálu nevětví.
 * TODO(#257): telefon (přepis hovoru v místnosti), ikona není rozhodnutá.
 * TODO(#324): sdílení z jiných aplikací, ikona není rozhodnutá.
 */
export const channelKinds = {
  storefront: storefrontChannel,
  sms: smsChannel,
  email: emailChannel,
} as const satisfies Record<string, ChannelKind>;

export type ChannelName = keyof typeof channelKinds;

/**
 * Kanál podle jména z API (`room_messages.channel`), nebo `undefined`, když ho registr ještě
 * nezná (telefon, sdílení): zpráva se pak ukáže bez kanálu, nic nespadne.
 */
export function channelNamed(name: string): ChannelName | undefined {
  return isChannelName(name) ? name : undefined;
}

const isChannelName = (name: string): name is ChannelName => Object.hasOwn(channelKinds, name);
