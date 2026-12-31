import type { ReactElement } from 'react';
import type { RoomStamp } from '@/ui/conversation/bubble/forms/room/roomStamp';
import type { StatusBadge } from '@/room/messages/status/statusBadges';
import type { RoomMessage } from '@/room/history/roomSource';

/** Co bublina zprávy potřebuje kromě zprávy samotné: popisek (čas, kanál), místnost a odznak stavu. */
export type AuthorContext = { readonly stamp: RoomStamp; readonly roomId: string; readonly badge?: StatusBadge };

/**
 * Autor zprávy v místnosti (`author_kind` z API): z jeho zprávy udělá bublinu jeho druhu
 * (zákazník, Bára jako AI, ty osobně) s podpisem, kanálem a časem.
 */
export type RoomAuthor = (message: RoomMessage, context: AuthorContext) => ReactElement;
