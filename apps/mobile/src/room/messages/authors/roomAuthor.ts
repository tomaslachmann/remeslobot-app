import type { ReactElement } from 'react';
import type { RoomStamp } from '../../../ui/conversation/bubble/forms/room/roomStamp';
import type { RoomMessage } from '../../history/roomSource';

/** Co bublina zprávy potřebuje kromě zprávy samotné: popisek (čas, kanál) a místnost. */
export type AuthorContext = { readonly stamp: RoomStamp; readonly roomId: string };

/**
 * Autor zprávy v místnosti (`author_kind` z API): z jeho zprávy udělá bublinu jeho druhu
 * (zákazník, Bára jako AI, ty osobně) s podpisem, kanálem a časem.
 */
export type RoomAuthor = (message: RoomMessage, context: AuthorContext) => ReactElement;
