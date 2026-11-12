// Režim A (`live`): GPT-Live s client delegation. Na `session.delegation.created` pošleme přepis mozku
// z registru src/brains (výchozí Haiku, `?backend=sonnet|luna`) se streamem a text vracíme průběžně po
// větách jako víc `session.commentary.append` se stejným delegation_id (guides/live-delegation: „You can
// send multiple updates with the same client delegation ID“, nejvýš 500 tokenů na append; konec delegace
// se nijak neznačí). Krátká věta před nástrojem jde jako průběžná zpráva („podívám se do kalendáře“).
import { SentenceChunker } from '../../../../../voice-latency/src/reply/model/sentences.ts';
import { backendPrompt, textOutputPreamble } from '../../../backend/prompt.ts';
import { brainNamed } from '../../../brains/brain.ts';
import { profileInstructions } from '../../../callers/profile-prompt.ts';
import { settings } from '../../../config/settings.ts';
import { toolsFor } from '../../../tools/registry.ts';
import type { CallContext, ModeSession, VoiceMode } from '../../mode.ts';
import { openLive, type LiveSession, type LiveVariant } from '../live-session.ts';

const RESULT_PREFIX = 'result_';
const PART = '~';

async function delegate(id: string, createdAt: number, session: LiveSession): Promise<void> {
  const { call, journal, hangUp, option, profile } = session.context;
  const snapshot = session.transcript.render();
  const brain = brainNamed(option('backend') ?? 'haiku', {
    system: `${backendPrompt}${textOutputPreamble}${profileInstructions(profile)}`,
    tools: toolsFor(option('tools')),
    effort: option('effort'),
    context: { call, journal, mode: 'live', hangUp },
  });
  const sent: string[] = [];
  let firstSentAt: number | null = null;
  let superseded = false;
  const send = (sentence: string) => {
    if (!session.delegations.isCurrent(id)) return void (superseded = true);
    session.send({ type: 'session.commentary.append', event_id: `${RESULT_PREFIX}${id}${PART}${sent.length}`, delegation_id: id, content: sentence });
    firstSentAt ??= Date.now();
    session.delegations.resultSent(id, firstSentAt);
    sent.push(sentence);
  };
  const chunkers = new Map<number, SentenceChunker>();
  const chunker = (round: number) => chunkers.get(round) ?? chunkers.set(round, new SentenceChunker()).get(round)!;
  try {
    await brain.turn(
      `Přepis hovoru (může mít chyby):\n${snapshot}`,
      {
        text: (delta, round) => chunker(round).push(delta).forEach(send),
        roundDone(round) {
          const rest = chunker(round).flush();
          if (rest !== null) send(rest);
        },
      },
      new AbortController().signal,
    );
  } catch (error) {
    session.log('backend_error', { delegation: id, reason: (error as Error).message });
  }
  session.log('delegation_result', {
    delegation: id,
    model: brain.model,
    created_at: createdAt,
    sent_at: firstSentAt,
    done_at: Date.now(),
    superseded,
    transcript: snapshot,
    text: sent.join(' '),
    parts: sent.length,
  });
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
    if (clientEventId.startsWith(RESULT_PREFIX)) session.delegations.answered(clientEventId.slice(RESULT_PREFIX.length).split(PART)[0]!, at);
  },
};

export const liveMode: VoiceMode = { name: 'live', open: (context: CallContext): ModeSession => openLive(variant, context) };
