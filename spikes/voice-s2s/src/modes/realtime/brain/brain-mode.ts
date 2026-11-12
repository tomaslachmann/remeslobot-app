// Režim B1 (`brain`): gpt-realtime odpovídá sám s promptem Báry a mock nástroji (function calling).
// Porušuje ADR 0041 (s modelem jen přes náš port): slouží ke srovnání a jako kandidát na samostatného
// hlasového agenta, ne jako cesta do aplikace.
import { realtimeBrainCore } from '../../../backend/prompt.ts';
import { Transcript } from '../../../backend/transcript.ts';
import { settings } from '../../../config/settings.ts';
import { realtimeTools } from '../../../tools/openai-format.ts';
import { parseArguments, runTool, toolsFor } from '../../../tools/registry.ts';
import type { CallContext, ModeSession, VoiceMode } from '../../mode.ts';
import { historyStrategy } from '../history/history.ts';
import { openRealtime, type RealtimeVariant } from '../realtime-session.ts';

function open(context: CallContext): ModeSession {
  const transcript = new Transcript();
  const history = historyStrategy(context.option('history'));
  const variant: RealtimeVariant = {
    name: 'brain',
    label: 'model',
    createResponse: true,
    session: () => ({
      // Oddíl o výstupu (jazyk, nebo `&prompt=` u textu) přidá výstup z registru output/.
      instructions: realtimeBrainCore,
      tools: realtimeTools(toolsFor(context.option('tools'))),
      tool_choice: 'auto',
      reasoning: { effort: settings.realtime.reasoningEffort },
    }),
    observe: (event, session) => history.observe(event, session),
    transcribed: (text) => transcript.addTurn('caller', text),
    spoken: (text) => transcript.addTurn('bara', text),
    responseDone(response, _at, session) {
      const calls = (response?.output ?? []).filter((item: any) => item.type === 'function_call');
      if (calls.length === 0) return;
      for (const call of calls) {
        const result = runTool(String(call.name), parseArguments(call.arguments), {
          call: context.call,
          journal: context.journal,
          mode: 'brain',
          hangUp: context.hangUp,
          callerNumber: context.callerNumber,
        });
        session.send({
          type: 'conversation.item.create',
          item: { type: 'function_call_output', call_id: call.call_id, output: JSON.stringify(result) },
        });
      }
      // Bára se rozloučila už v téže odpovědi před end_call: druhé rozloučení po výsledku nástroje nepřidávat.
      const farewellSpoken = calls.every((call: any) => call.name === 'end_call') && (response?.output ?? []).some((item: any) => item.type === 'message' && JSON.stringify(item.content ?? []).includes('"text":"'));
      if (!farewellSpoken) session.send({ type: 'response.create' });
      session.log('tool_followup', { calls: calls.map((call: any) => call.name), transcript: transcript.render() });
    },
  };
  return openRealtime(variant, context);
}

export const brainMode: VoiceMode = { name: 'brain', open };
