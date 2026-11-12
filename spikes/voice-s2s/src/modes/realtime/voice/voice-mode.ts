// Režim B2 (`voice`): gpt-realtime jen jako ucho a hlas. VAD a přepis z Realtime (create_response vypnuté),
// odpověď od Claude Haiku (stejné nástroje jako režim live), Realtime ji jen vysloví: response.create
// s prázdným kontextem a instrukcí „řekni přesně“ (vzor „Create responses with no context“ v dokumentaci).
// Doslovnost měříme porovnáním textu Haiku s přepisem toho, co Realtime řekl.
import { askHaiku, haikuCostUsd } from '../../../backend/haiku.ts';
import { Transcript } from '../../../backend/transcript.ts';
import { compareVerbatim } from '../../../metrics/verbatim.ts';
import type { CallContext, ModeSession, VoiceMode } from '../../mode.ts';
import { languageSection } from '../../../speech/language.ts';
import { openRealtime, type RealtimeVariant } from '../realtime-session.ts';

const voiceInstructions = `Jsi jen hlas české asistentky Báry. Nic nevymýšlej a na nic neodpovídej sama. Vždy vyslov přesně a celý text, který dostaneš, česky, s přirozenou českou výslovností, klidně a přátelsky.
${languageSection}`;

const sayExactly = (text: string) =>
  `Vyslov česky přesně tento text, slovo od slova. Nic nepřidávej, nevynechávej ani neměň:\n${text}\n${languageSection}`;

function open(context: CallContext): ModeSession {
  const { call, journal } = context;
  const transcript = new Transcript();
  const intended: { n: number; text: string; requestedAt: number }[] = [];
  let turn = 0;

  const variant: RealtimeVariant = {
    name: 'voice',
    label: 'verbatim',
    createResponse: false,
    session: () => ({ instructions: voiceInstructions, tools: [] }),
    transcribed(text, itemId, at, session) {
      if (text.trim() === '') return;
      transcript.addTurn('caller', text);
      const n = ++turn;
      const snapshot = transcript.render();
      void askHaiku(snapshot, { call, journal, mode: 'voice', hangUp: context.hangUp }).then(
        (reply) => {
          const doneAt = Date.now();
          const current = n === turn;
          if (current && reply.text !== '') {
            intended.push({ n, text: reply.text, requestedAt: Date.now() });
            session.send({
              type: 'response.create',
              response: { input: [], instructions: sayExactly(reply.text), tools: [], metadata: { turn: String(n) } },
            });
          }
          session.log('backend', {
            turn: n,
            item: itemId,
            transcript_at: at,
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
        },
        (error: Error) => session.log('backend_error', { turn: n, reason: error.message }),
      );
    },
    spoken(text, responseId, _at, session) {
      const expected = intended.shift();
      transcript.addTurn('bara', text);
      if (expected === undefined) return;
      session.log('verbatim', { turn: expected.n, response: responseId, intended: expected.text, spoken: text, ...compareVerbatim(expected.text, text) });
    },
  };
  return openRealtime(variant, context);
}

export const voiceMode: VoiceMode = { name: 'voice', open };
