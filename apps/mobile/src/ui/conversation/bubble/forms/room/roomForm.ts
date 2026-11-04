import { bubbleSizes, radii, typography } from '../../../../theme';
import type { BubbleForm } from '../bubbleForm';
import { RoomLabel } from './RoomLabel';
import { roomDetails, type RoomStamp } from './roomStamp';

/**
 * Bublina v místnosti podle obrazovek návrhu (9a, 17a–c, 30d, 7d, 7i, 7j): 15/21, odsazení
 * 10 × 14, zaoblení 20 s ocáskem 6. Nad ní vždy popisek s podpisem a časem, ať se Bára
 * vždy podepíše jako AI (rozhodnutí manažera k #425); obrazovka ho vynechat nemůže.
 */
export const roomForm: BubbleForm<RoomStamp> = {
  frame: { borderRadius: radii.roomBubble, ...bubbleSizes.room },
  text: typography.message,
  details: roomDetails,
  Label: RoomLabel,
};
