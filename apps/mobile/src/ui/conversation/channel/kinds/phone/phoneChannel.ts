import type { ChannelKind } from '@/ui/conversation/channel/channelKind';

/**
 * Telefon v historii místnosti (přepis hovoru, #183): u každé zprávy je vidět kanál, proto má
 * zatím jen slovo „telefon“ (rozhodnutí manažera k #183).
 * TODO(#459): ikona kanálu, až ji návrh nakreslí.
 */
export const phoneChannel: ChannelKind = { label: 'telefon' };
