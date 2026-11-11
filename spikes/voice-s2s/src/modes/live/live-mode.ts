// Režim A (`live`): GPT-Live (gpt-live-1) jako hlasová vrstva s client delegation. Na
// `session.delegation.created` pošleme přepis Claude Haiku (s mock nástroji) a výsledek vrátíme přes
// `session.commentary.append`. Zvuk 16 kHz jde oběma směry bez převzorkování.
// Dokumentace: guides/voice-websockets?api=live, guides/live-delegation, guides/live-conversations.
import { haikuCostUsd, askHaiku } from '../../backend/haiku.ts';
import { Transcript } from '../../backend/transcript.ts';
import { settings } from '../../config/settings.ts';
import { EventSocket, type ServerEvent } from '../../openai/event-socket.ts';
import type { CallContext, ModeSession, VoiceMode } from '../mode.ts';
import { Delegations } from './delegations.ts';
import { liveInstructions } from './instructions.ts';

/** Kolik zvuku od volajícího držíme, než GPT-Live potvrdí start (pak ho dopošleme). */
const MAX_PENDING_FRAMES = 250;

function open(context: CallContext): ModeSession {
  const { call, journal, outbound } = context;
  const transcript = new Transcript();
  const delegations = new Delegations();
  const pending: Buffer[] = [];
  let started = false;
  let closing = false;

  const log = (type: string, data: Record<string, unknown>) => journal.write({ type, call, mode: 'live', ...data });

  const socket: EventSocket = new EventSocket(settings.live.url, {
    open() {
      const delegation =
        settings.live.acknowledgementDelayMs === null
          ? { type: 'client' }
          : { type: 'client', acknowledgement_delay_ms: settings.live.acknowledgementDelayMs };
      socket.send({
        type: 'session.start',
        event_id: 'start',
        session: {
          model: settings.live.model,
          instructions: liveInstructions,
          audio: { format: { type: 'audio/pcm', rate: settings.live.rate }, output: { voice: settings.live.voice } },
          delegation,
          input: [{ type: 'message', role: 'assistant', content: [{ type: 'output_text', text: settings.greeting }] }],
        },
      });
      log('openai_open', { model: settings.live.model, voice: settings.live.voice });
    },
    event: (event, at) => handle(event, at),
    closed: (code, reason) => log('openai_closed', { code, reason }),
    failed: (reason) => log('openai_error', { reason }),
  });

  const sendAudio = (frame: Buffer) => socket.send({ type: 'session.input_audio.append', audio: frame.toString('base64') });

  async function delegate(id: string, createdAt: number): Promise<void> {
    const snapshot = transcript.render();
    const askedAt = Date.now();
    try {
      const reply = await askHaiku(snapshot, { call, journal, mode: 'live', hangUp: context.hangUp });
      const doneAt = Date.now();
      const current = delegations.isCurrent(id);
      if (current && reply.text !== '') {
        socket.send({ type: 'session.commentary.append', event_id: `result_${id}`, delegation_id: id, content: reply.text });
        delegations.resultSent(id, Date.now());
      }
      log('backend', {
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
      log('backend_error', { delegation: id, reason: (error as Error).message });
    }
  }

  function handle(event: ServerEvent, at: number): void {
    switch (event.type) {
      case 'session.started':
        started = true;
        log('openai_started', { session_id: event.session?.id, expires_at: event.session?.expires_at });
        for (const frame of pending.splice(0)) sendAudio(frame);
        return;
      case 'session.output_audio.delta':
        outbound.enqueue(Buffer.from(String(event.delta), 'base64'), delegations.label());
        log('live_audio', { bytes: Math.floor((String(event.delta).length * 3) / 4), start_ms: event.start_ms, end_ms: event.end_ms });
        return;
      case 'session.input_transcript.delta':
        transcript.append('caller', String(event.delta));
        log('transcript_in', { delta: event.delta, start_ms: event.start_ms, end_ms: event.end_ms });
        return;
      case 'session.output_transcript.delta':
        transcript.append('bara', String(event.delta));
        log('transcript_out', { delta: event.delta, start_ms: event.start_ms, end_ms: event.end_ms, label: delegations.label() });
        return;
      case 'session.delegation.created': {
        const id = String(event.delegation?.id);
        delegations.created(id, at);
        log('delegation', { delegation: id, target: event.delegation?.target, offset_ms: event.offset_ms });
        void delegate(id, at);
        return;
      }
      case 'session.commentary.appended':
        delegations.appended(String(event.client_event_id ?? '').replace(/^result_/, ''), at);
        log('commentary_appended', { client_event_id: event.client_event_id, start_ms: event.start_ms, end_ms: event.end_ms });
        return;
      case 'session.usage.updated':
        log('usage', { seconds: event.usage?.seconds, cost_usd: ((event.usage?.seconds ?? 0) / 60) * settings.live.usdPerMinute });
        return;
      case 'session.closed':
        log('openai_session_closed', { reason: event.reason, seconds: event.usage?.seconds });
        socket.close();
        return;
      default:
        log('openai_event', { event: JSON.stringify(event).slice(0, 600) });
    }
  }

  return {
    audio(frame) {
      if (closing) return;
      if (started) sendAudio(frame);
      else if (pending.length < MAX_PENDING_FRAMES) pending.push(frame);
    },
    callerStarted() {},
    close() {
      if (closing) return;
      closing = true;
      socket.send({ type: 'session.close' });
      // Konečnou spotřebu nese session.closed; když nepřijde do 10 s, spojení zavřeme.
      setTimeout(() => socket.close(), 10_000).unref();
    },
  };
}

export const liveMode: VoiceMode = { name: 'live', open };
