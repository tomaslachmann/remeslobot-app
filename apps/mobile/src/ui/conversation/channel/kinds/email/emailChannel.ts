import type { ChannelKind } from '@/ui/conversation/channel/channelKind';

/**
 * E-mail v historii místnosti (#183). Návrh ho v popisku nekreslí a ikonu si nevymýšlíme
 * (rozhodnutí manažera k #183), proto má zatím jen slovo „e-mail“.
 * TODO(#459): ikona kanálu, až ji návrh nakreslí.
 */
export const emailChannel: ChannelKind = { label: 'e-mail' };
