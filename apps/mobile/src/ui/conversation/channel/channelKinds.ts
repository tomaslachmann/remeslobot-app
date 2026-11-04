import type { ChannelKind } from './channelKind';
import { smsChannel } from './kinds/sms/smsChannel';
import { storefrontChannel } from './kinds/storefront/storefrontChannel';

/**
 * Registr kanálů v popisku zprávy. Jen kanály, které návrh kreslí (17a–c): výloha a SMS.
 * Nový kanál = nový modul a záznam tady, popisek se podle kanálu nevětví.
 * TODO(#183): e-mail v historii místnosti, až ho návrh nakreslí (ikona není rozhodnutá).
 * TODO(#257): telefon (přepis hovoru v místnosti), ikona není rozhodnutá.
 * TODO(#324): sdílení z jiných aplikací, ikona není rozhodnutá.
 */
export const channelKinds = {
  storefront: storefrontChannel,
  sms: smsChannel,
} as const satisfies Record<string, ChannelKind>;

export type ChannelName = keyof typeof channelKinds;
