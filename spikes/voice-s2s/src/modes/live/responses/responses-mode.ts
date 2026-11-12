// Režim `live-oai`: GPT-Live s Responses delegation, backend hostuje OpenAI (výchozí gpt-6-luna,
// `?backend=` přebije). Kontext hovoru drží GPT-Live sám; my jen obsloužíme mock nástroje:
// vnořené `response.output_item.done` s function_call → `response.item.create` s výsledkem → `response.create`.
// Volání čteme z output_item.done, protože přeposlané `response.completed` má `output` prázdné (dokumentace);
// `response.create` smí přijít před dokončením odpovědi, backend pak pokračuje po ní (parallel_tool_calls: false).
// Dokumentace: guides/live-delegation (Responses delegation), api-reference live client/server events.
import { responsesBackendPrompt } from '../../../backend/prompt.ts';
import { settings } from '../../../config/settings.ts';
import type { ServerEvent } from '../../../openai/event-socket.ts';
import { parseArguments, runTool, toolsFor } from '../../../tools/registry.ts';
import { responsesTools } from '../../../tools/openai-format.ts';
import type { CallContext, ModeSession, VoiceMode } from '../../mode.ts';
import { profileInstructions } from '../../../callers/profile-prompt.ts';
import { openLive, type LiveSession, type LiveVariant } from '../live-session.ts';
import { responsesCostUsd } from './cost.ts';

const NAME = 'live-oai';

/** Průběh jedné delegace na backendu (může mít víc odpovědí, když volá nástroje). */
type Pending = { createdAt: number; text: string; toolCalls: string[]; responses: number; firstTextAt: number | null };

export function responsesMode(): VoiceMode {
  const pending = new Map<string, Pending>();
  const backendModel = (session: LiveSession) => session.context.option('backend') ?? settings.responsesBackend.model;

  function completed(delegationId: string, event: ServerEvent, at: number, session: LiveSession, state: Pending): void {
    const response = event.response ?? {};
    state.responses += 1;
    const usage = response.usage ?? null;
    session.log('backend', {
      provider: 'openai',
      model: response.model ?? backendModel(session),
      delegation: delegationId,
      created_at: state.createdAt,
      first_text_at: state.firstTextAt,
      // Výsledek má GPT-Live v ruce s prvním textem backendu (obdoba commentary.append v režimu live).
      sent_at: state.text === '' ? null : state.firstTextAt,
      done_at: at,
      status: response.status,
      text: state.text,
      tools: state.toolCalls,
      round: state.responses,
      usage,
      cached_tokens: usage?.input_tokens_details?.cached_tokens ?? 0,
      cost_usd: responsesCostUsd(response.model ?? backendModel(session), usage),
    });
    // Další kolo (po výsledku nástroje) loguje jen svůj text a svá volání.
    state.text = '';
    state.toolCalls = [];
    state.firstTextAt = null;
  }

  function responseEvent(delegationId: string, event: ServerEvent, at: number, session: LiveSession): void {
    const state = pending.get(delegationId);
    if (state === undefined) {
      session.log('openai_event', { delegation: delegationId, event: JSON.stringify(event).slice(0, 600) });
      return;
    }
    switch (event.type) {
      case 'response.output_text.delta':
        state.firstTextAt ??= at;
        state.text += String(event.delta ?? '');
        session.delegations.answered(delegationId, at);
        return;
      case 'response.output_item.done': {
        const item = event.item ?? {};
        if (item.type !== 'function_call') return;
        const { call, journal, hangUp } = session.context;
        const result = runTool(String(item.name), parseArguments(item.arguments), { call, journal, mode: NAME, hangUp });
        state.toolCalls.push(String(item.name));
        session.send({
          type: 'response.item.create',
          event_id: `tool_${String(item.call_id)}`,
          item: { type: 'function_call_output', call_id: item.call_id, output: JSON.stringify(result) },
        });
        session.send({ type: 'response.create', event_id: `continue_${String(item.call_id)}` });
        return;
      }
      case 'response.completed':
      case 'response.failed':
      case 'response.incomplete':
        completed(delegationId, event, at, session, state);
        return;
      case 'response.created':
      case 'response.in_progress':
      case 'response.output_text.done':
      case 'response.content_part.added':
      case 'response.content_part.done':
      case 'response.output_item.added':
      case 'response.function_call_arguments.delta':
      case 'response.function_call_arguments.done':
        return;
      default:
        session.log('openai_event', { delegation: delegationId, event: JSON.stringify(event).slice(0, 600) });
    }
  }

  const variant: LiveVariant = {
    name: NAME,
    delegation: () => ({}),
    delegationCreated(id, _event, at) {
      pending.set(id, { createdAt: at, text: '', toolCalls: [], responses: 0, firstTextAt: null });
    },
    responseEvent,
  };

  return {
    name: NAME,
    open(context: CallContext): ModeSession {
      const model = context.option('backend') ?? settings.responsesBackend.model;
      return openLive(
        {
          ...variant,
          delegation: () => ({
            type: 'responses',
            responses: {
              model,
              instructions: `${responsesBackendPrompt}${profileInstructions(context.profile)}`,
              tools: responsesTools(toolsFor(context.option('tools'))),
              tool_choice: 'auto',
              parallel_tool_calls: false,
              reasoning: { effort: settings.responsesBackend.reasoningEffort },
              max_output_tokens: settings.responsesBackend.maxOutputTokens,
            },
          }),
        },
        context,
      );
    },
  };
}

export const liveOaiMode: VoiceMode = responsesMode();
