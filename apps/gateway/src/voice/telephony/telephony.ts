import type { IncomingMessage, ServerResponse } from 'node:http';
import type { callJournal } from '../calls/journal.ts';
import type { attachCallMedia, CallMedia } from '../media/socket.ts';

export interface Call {
  id: string;
  from: string | null;
  to: string;
  journal: ReturnType<typeof callJournal>;
  /** Konec hovoru u operátora. Zavřená média hlásí `CallMedia.signal`, hovor při tom může běžet dál. */
  ended: AbortSignal;
  hangup(): Promise<void>;
  transfer(number: string): Promise<void>;
}

export type Connected = (call: Call, media: CallMedia) => void | Promise<void>;
export type Telephony = (req: IncomingMessage, res: ServerResponse, reserve: ReturnType<typeof attachCallMedia>) => Promise<void>;
