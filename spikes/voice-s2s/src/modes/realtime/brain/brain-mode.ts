// Režim B1 (`brain`): gpt-realtime odpovídá sám s promptem Báry a mock nástroji (function calling).
// Porušuje ADR 0041 (s modelem jen přes náš port): slouží ke srovnání a jako kandidát na samostatného
// hlasového agenta, ne jako cesta do aplikace.
import { realtimeBrainCore } from '../../../backend/prompt.ts';
import { Transcript } from '../../../backend/transcript.ts';
import { settings } from '../../../config/settings.ts';
import { realtimeTools } from '../../../tools/openai-format.ts';
import { openToolSession, parseArguments } from '../../../tools/registry.ts';
import type { CallContext, ModeSession, VoiceMode } from '../../mode.ts';
import { historyStrategy } from '../history/history.ts';
import { openRealtime, type RealtimeVariant } from '../realtime-session.ts';

function open(context: CallContext): ModeSession {
  const transcript = new Transcript();
  const history = historyStrategy(context.option('history'));
  const executedCalls = new Set<string>();
  // #1006: sada nástrojů za jedním rozhraním (mock hned, `tools=backend` po HTTP s instrukcemi z backendu).
  const toolSet = openToolSession(context.option('tools'), { call: context.call, journal: context.journal, mode: 'brain', hangUp: context.hangUp, callerNumber: context.callerNumber });
  const variant: RealtimeVariant = {
    name: 'brain',
    label: 'model',
    createResponse: true,
    session: () => ({
      // Oddíl o výstupu (jazyk, nebo `&prompt=` u textu) přidá výstup z registru output/.
      instructions: toolSet.instructions ?? realtimeBrainCore,
      tools: realtimeTools(toolSet.definitions),
      tool_choice: 'auto',
      reasoning: { effort: settings.realtime.reasoningEffort },
    }),
    observe: (event, session) => history.observe(event, session),
    phrases: () => toolSet.phrases,
    // Kontrola vět neprošla ani napodruhé: vzkaz řemeslníkovi a zavěšení, až šablona předání dozní.
    handOff: () => (toolSet.handOff(), context.hangUp('check_handoff')),
    transcribed: (text) => (transcript.addTurn('caller', text), toolSet.heard(text)),
    spoken: (text) => (transcript.addTurn('bara', text), toolSet.said(text)),
    async responseDone(response, _at, session) {
      // Zrušená nebo nedokončená generace nesmí provést zápis ani vytvořit další odpověď.
      if (response?.status !== 'completed') return;
      const calls = (response.output ?? []).filter((item: any) => {
        if (item.type !== 'function_call' || item.status !== 'completed' || typeof item.call_id !== 'string' || executedCalls.has(item.call_id)) return false;
        executedCalls.add(item.call_id);
        return true;
      });
      if (calls.length === 0) return;
      for (const call of calls) {
        const args = parseArguments(call.arguments);
        const result = await toolSet.run(String(call.name), args);
        // Výsledek nástroje (u `tools=backend` z našeho backendu) je důkaz pro soudce vět.
        session.recordTool?.({
          callId: String(call.call_id),
          name: String(call.name),
          arguments: structuredClone(args),
          result: structuredClone(result),
          recordedAt: Date.now(),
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
  const opened = openRealtime(variant, context);
  return { ...opened, close: () => (opened.close(), toolSet.close()) };
}

export const brainMode: VoiceMode = { name: 'brain', open };
