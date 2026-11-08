import { bubbleSizes, radii, typography } from '@/ui/theme';
import type { BubbleForm } from '@/ui/conversation/bubble/forms/bubbleForm';
import { RoomLabel } from './RoomLabel';
import { roomDetails, type RoomStamp } from './roomStamp';

/**
 * Bublina v místnosti podle obrazovek návrhu (9a, 17a–c, 30d, 7d, 7i, 7j): 15/21, odsazení
 * 10 × 14, zaoblení 20 s ocáskem 6, nejvýš 84 % šířky. Nad ní vždy popisek s podpisem a časem, ať se Bára
 * vždy podepíše jako AI (rozhodnutí manažera k #425); obrazovka ho vynechat nemůže.
 */
export const roomForm: BubbleForm<RoomStamp> = {
  message: { maxWidth: bubbleSizes.maxWidth.room },
  frame: { borderRadius: radii.panel, ...bubbleSizes.room },
  text: typography.message,
  details: roomDetails,
  Label: RoomLabel,
};
