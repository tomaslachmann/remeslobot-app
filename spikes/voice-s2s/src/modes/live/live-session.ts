// Společné jádro režimů GPT-Live (`live` s client delegation na Haiku, `live-oai` s Responses delegation):
// WebSocket /v1/live/sessions, session.start, zvuk PCM 16 kHz oběma směry bez převzorkování, přepisy obou
// stran, značky zvuku podle stavu delegace, spotřeba a zavření. Varianta dodává jen delegaci a reakce na ni.
// Dokumentace: guides/voice-websockets?api=live, guides/live-delegation, guides/live-conversations.
import { Transcript } from '../../backend/transcript.ts';
import { settings } from '../../config/settings.ts';
import { profileInstructions } from '../../callers/profile-prompt.ts';
import { EventSocket, type ServerEvent } from '../../openai/event-socket.ts';
import { openAiUrl } from '../../openai/host.ts';
import type { CallContext, ModeSession } from '../mode.ts';
import { Delegations } from './delegations.ts';
import { liveInstructions } from './instructions.ts';

/** Kolik zvuku od volajícího držíme, než GPT-Live potvrdí start (pak ho dopošleme). */
const MAX_PENDING_FRAMES = 250;

export type LiveSession = {
  send(event: { type: string; [key: string]: unknown }): string;
  log(type: string, data: Record<string, unknown>): void;
  readonly transcript: Transcript;
  readonly delegations: Delegations;
  readonly context: CallContext;
};

export type LiveVariant = {
  readonly name: string;
  /** Pole `delegation` v session.start. */
  delegation(): Record<string, unknown>;
  delegationCreated(id: string, event: ServerEvent, at: number, session: LiveSession): void;
  /** Vnořená událost Responses backendu (`response.event`), jen u Responses delegation. */
  responseEvent?(delegationId: string, event: ServerEvent, at: number, session: LiveSession): void;
  commentaryAppended?(clientEventId: string, at: number, session: LiveSession): void;
};

export function openLive(variant: LiveVariant, context: CallContext): ModeSession {
  const { call, journal, outbound } = context;
  const pending: Buffer[] = [];
  let started = false;
  let closing = false;

  const log = (type: string, data: Record<string, unknown>) => journal.write({ type, call, mode: variant.name, ...data });
  const socket: EventSocket = new EventSocket(openAiUrl(context.option, settings.live.path), { call, mode: variant.name }, {
    open() {
      socket.send({
        type: 'session.start',
        event_id: 'start',
        session: {
          model: settings.live.model,
          instructions: `${liveInstructions}${profileInstructions(context.profile)}`,
          audio: { format: { type: 'audio/pcm', rate: settings.live.rate }, output: { voice: settings.live.voice } },
          delegation: variant.delegation(),
          store: settings.openAiStore,
          input: [{ type: 'message', role: 'assistant', content: [{ type: 'output_text', text: settings.greeting }] }],
        },
      });
      log('openai_open', { region: context.option('region') ?? 'global', model: settings.live.model, voice: settings.live.voice, delegation: variant.delegation() });
    },
    event: (event, at) => handle(event, at),
    closed: (code, reason) => log('openai_closed', { code, reason }),
    failed: (reason) => log('openai_error', { reason }),
  });
  const session: LiveSession = {
    send: (event) => socket.send(event),
    log,
    transcript: new Transcript(),
    delegations: new Delegations(),
    context,
  };
  const sendAudio = (frame: Buffer) => socket.send({ type: 'session.input_audio.append', audio: frame.toString('base64') });

  function handle(event: ServerEvent, at: number): void {
    switch (event.type) {
      case 'session.started':
        started = true;
        log('openai_started', { session_id: event.session?.id, expires_at: event.session?.expires_at });
        for (const frame of pending.splice(0)) sendAudio(frame);
        return;
      case 'session.output_audio.delta':
        outbound.enqueue(Buffer.from(String(event.delta), 'base64'), session.delegations.label());
        return;
      case 'session.input_transcript.delta':
        session.transcript.append('caller', String(event.delta));
        log('transcript_in', { delta: event.delta, start_ms: event.start_ms, end_ms: event.end_ms });
        return;
      case 'session.output_transcript.delta':
        session.transcript.append('bara', String(event.delta));
        log('transcript_out', { delta: event.delta, start_ms: event.start_ms, end_ms: event.end_ms, label: session.delegations.label() });
        return;
      case 'session.delegation.created': {
        const id = String(event.delegation?.id);
        session.delegations.created(id, at);
        log('delegation', { delegation: id, target: event.delegation?.target, response_id: event.delegation?.response_id, offset_ms: event.offset_ms });
        variant.delegationCreated(id, event, at, session);
        return;
      }
      case 'response.event':
        variant.responseEvent?.(String(event.delegation_id ?? ''), event.event ?? {}, at, session);
        return;
      case 'session.commentary.appended':
        log('commentary_appended', { client_event_id: event.client_event_id, start_ms: event.start_ms, end_ms: event.end_ms });
        variant.commentaryAppended?.(String(event.client_event_id ?? ''), at, session);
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
