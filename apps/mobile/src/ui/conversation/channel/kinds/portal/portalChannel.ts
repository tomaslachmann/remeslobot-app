import type { ChannelKind } from '@/ui/conversation/channel/channelKind';

/**
 * Portál zákazníka (#274): dotaz „Mám dotaz“ ze stránky z osobního odkazu. Do portálu se neodpovídá,
 * takže kanál je jen v popisku zprávy, nikdy v nabídce psaní; zatím jen slovo.
 * TODO(#459): ikona kanálu, až ji návrh nakreslí.
 */
export const portalChannel: ChannelKind = { label: 'portál' };
