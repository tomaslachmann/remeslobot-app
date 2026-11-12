// Režim A (`live`): GPT-Live s client delegation. Na `session.delegation.created` pošleme přepis
// Claude Haiku (s mock nástroji) a výsledek vrátíme přes `session.commentary.append`.
import { askHaiku, haikuCostUsd } from '../../../backend/haiku.ts';
import { settings } from '../../../config/settings.ts';
import type { CallContext, ModeSession, VoiceMode } from '../../mode.ts';
import { openLive, type LiveSession, type LiveVariant } from '../live-session.ts';

const RESULT_PREFIX = 'result_';

async function delegate(id: string, createdAt: number, session: LiveSession): Promise<void> {
  const { call, journal, hangUp } = session.context;
  const snapshot = session.transcript.render();
  const askedAt = Date.now();
  try {
    const reply = await askHaiku(snapshot, { call, journal, mode: 'live', hangUp });
    const doneAt = Date.now();
    const current = session.delegations.isCurrent(id);
    if (current && reply.text !== '') {
      session.send({ type: 'session.commentary.append', event_id: `${RESULT_PREFIX}${id}`, delegation_id: id, content: reply.text });
      session.delegations.resultSent(id, Date.now());
    }
    session.log('backend', {
      provider: 'anthropic',
      delegation: id,
      created_at: createdAt,
      asked_at: askedAt,
      done_at: doneAt,
      sent_at: current ? Date.now() : null,
      superseded: !current,
      transcript: snapshot,
      text: reply.text,
      tools: reply.toolCalls,
      rounds: reply.rounds,
      stop_reasons: reply.stopReasons,
      input_tokens: reply.inputTokens,
      output_tokens: reply.outputTokens,
      cost_usd: haikuCostUsd(reply),
    });
  } catch (error) {
    session.log('backend_error', { delegation: id, reason: (error as Error).message });
  }
}

const variant: LiveVariant = {
  name: 'live',
  delegation: () =>
    settings.live.acknowledgementDelayMs === null
      ? { type: 'client' }
      : { type: 'client', acknowledgement_delay_ms: settings.live.acknowledgementDelayMs },
  delegationCreated(id, _event, at, session) {
    void delegate(id, at, session);
  },
  commentaryAppended(clientEventId, at, session) {
    if (clientEventId.startsWith(RESULT_PREFIX)) session.delegations.answered(clientEventId.slice(RESULT_PREFIX.length), at);
  },
};

export const liveMode: VoiceMode = { name: 'live', open: (context: CallContext): ModeSession => openLive(variant, context) };
