import type { ChannelKind } from '@/ui/conversation/channel/channelKind';

/**
 * Sdílení z jiné aplikace v historii místnosti (#183): u každé zprávy je vidět kanál, proto má
 * zatím jen slovo „sdílení“ (rozhodnutí manažera k #183).
 * TODO(#459): ikona kanálu, až ji návrh nakreslí.
 */
export const shareChannel: ChannelKind = { label: 'sdílení' };
