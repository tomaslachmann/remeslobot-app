// Interní vstup relé (#219): API pošle `POST /internal/conversation/{firma}/{uživatel}` se
// sdíleným tajemstvím a zprávou ze slovníku `events/conversation.json`; gateway ji předá spojením
// aplikací toho uživatele. Vstup běží na vlastním portu, který se nevystavuje ven (`server.ts`).
// Bez tajemství je vypnutý.
import { createHash, timingSafeEqual } from 'node:crypto';
import type { IncomingMessage, ServerResponse } from 'node:http';
import type { ConversationStreamMessage } from '@remeslobot/contracts';
import type { ConversationRelay } from './relay.ts';

export const INTERNAL_PREFIX = '/internal/conversation/';

/** Největší zpráva, kterou relé přijme; nese i celý text volání modelu, co se nevejde, aplikace dočte ze záznamu. */
const MAX_BODY_BYTES = 64 * 1024;

const MESSAGE_TYPES: readonly string[] = ['turn_event', 'entry_added', 'proposal_raised', 'entries_erased', 'signature_requested'] satisfies ConversationStreamMessage['type'][];

export async function handleInternal(req: IncomingMessage, res: ServerResponse, relay: ConversationRelay, secret: string | undefined): Promise<void> {
  const [companyId, userId, ...rest] = (req.url ?? '').slice(INTERNAL_PREFIX.length).split('/');
  if (req.method !== 'POST' || !companyId || !userId || rest.length > 0) {
    res.writeHead(404).end();
    return;
  }
  if (secret === undefined || secret === '') {
    res.writeHead(503).end();
    return;
  }
  if (!authorized(req.headers.authorization, secret)) {
    res.writeHead(401).end();
    return;
  }
  const message = await readMessage(req);
  if (message === null) {
    res.writeHead(422).end();
    return;
  }
  relay.publish(decodeURIComponent(companyId), decodeURIComponent(userId), message);
  res.writeHead(202).end();
}

// Porovnávají se otisky SHA-256 stejné délky, takže doba porovnání neprozradí ani délku tajemství.
function authorized(header: string | undefined, secret: string): boolean {
  return timingSafeEqual(digest(header ?? ''), digest(`Bearer ${secret}`));
}

function digest(value: string): Buffer {
  return createHash('sha256').update(value).digest();
}

async function readMessage(req: IncomingMessage): Promise<ConversationStreamMessage | null> {
  const chunks: Buffer[] = [];
  let size = 0;
  for await (const chunk of req) {
    const buffer = Buffer.isBuffer(chunk) ? chunk : Buffer.from(String(chunk));
    size += buffer.length;
    if (size > MAX_BODY_BYTES) return null;
    chunks.push(buffer);
  }
  try {
    const parsed: unknown = JSON.parse(Buffer.concat(chunks).toString('utf8'));
    return isMessage(parsed) ? parsed : null;
  } catch {
    return null;
  }
}

// Tvar zprávy hlídá API (test proti slovníku); relé ověří jen druh, aby nepřeposlalo cokoli.
function isMessage(value: unknown): value is ConversationStreamMessage {
  return typeof value === 'object' && value !== null && 'type' in value && typeof value.type === 'string' && MESSAGE_TYPES.includes(value.type);
}
