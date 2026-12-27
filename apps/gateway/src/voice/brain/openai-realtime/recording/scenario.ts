import { RecordingError, type RecordingSession, type WireEvent } from './session.ts';

/**
 * Model, přepis, ticho a úsilí jako v PoC (`spike/18-turns`, `spikes/voice-s2s/src/config/settings.ts`). Tvar událostí je
 * ověřený proti typům oficiálního SDK `openai` 7.82.1.
 */
export const model = 'gpt-realtime-2.1';
/** Strop výstupu jedné odpovědi; hlídá ho server, před první odpovědí proto ověříme, že ho přijal. */
const maxOutputTokens = 600;
const sampleRate = 24_000;
const audioFormat = { type: 'audio/pcm', rate: sampleRate };

// Firma, volající i zakázka jsou vymyšlené.
const instructions = `Jsi Bára, AI asistentka vymyšlené firmy Koupelny Vzorek. Mluvíš česky, vykáš a odpovídáš
jednou krátkou větou. Nástroj volej, jen když se volající ptá na volný termín nebo chce nechat vzkaz.`;

const tools = [
  {
    type: 'function', name: 'free_slots', description: 'Volné termíny návštěvy v daném dni.',
    parameters: {
      type: 'object', additionalProperties: false, required: ['day', 'part_of_day', 'job'],
      properties: {
        day: { type: 'string', description: 'Den v týdnu' },
        part_of_day: { type: 'string', enum: ['morning', 'afternoon'] },
        job: { type: 'string', description: 'Co se má udělat' },
      },
    },
  },
  {
    type: 'function', name: 'leave_note', description: 'Vzkaz řemeslníkovi, doslova celý.',
    parameters: { type: 'object', additionalProperties: false, required: ['text'], properties: { text: { type: 'string' } } },
  },
];

const message = (role: 'user' | 'assistant', text: string, id?: string): WireEvent => ({
  type: 'conversation.item.create',
  item: { ...(id ? { id } : {}), type: 'message', role, content: [{ type: role === 'user' ? 'input_text' : 'output_text', text }] },
});

/** Vyžádá odpověď a počká na její konec. */
async function respond(session: RecordingSession, response: Record<string, unknown> = {}): Promise<WireEvent> {
  session.send({ type: 'response.create', response });
  return finished(session, await created(session));
}

async function created(session: RecordingSession): Promise<string> {
  return (await session.received((event) => event.type === 'response.created')).response.id;
}

function finished(session: RecordingSession, responseId: string): Promise<WireEvent> {
  return session.received((event) => event.type === 'response.done' && event.response.id === responseId);
}

/** Povel, u kterého nahráváme i odmítnutí: počká na potvrzení, nebo na chybu k němu. */
async function attempt(session: RecordingSession, command: WireEvent, confirmed: (event: WireEvent) => boolean): Promise<void> {
  const eventId = session.send(command, { mayFail: true });
  await session.received((event) => confirmed(event) || (event.type === 'error' && event.error.event_id === eventId));
}

async function configure(session: RecordingSession): Promise<void> {
  await session.received((event) => event.type === 'session.created');
  session.send({
    type: 'session.update',
    session: {
      type: 'realtime',
      output_modalities: ['text'],
      audio: {
        input: {
          format: audioFormat,
          transcription: { model: 'gpt-transcribe', language: 'cs' },
          turn_detection: { type: 'server_vad', silence_duration_ms: 500, create_response: true, interrupt_response: true },
        },
      },
      instructions, tools, tool_choice: 'auto', reasoning: { effort: 'low' }, max_output_tokens: maxOutputTokens, tracing: null,
    },
  });
  const updated = await session.received((event) => event.type === 'session.updated');
  if (updated.session?.max_output_tokens !== maxOutputTokens) throw new RecordingError('Krok configure: server nepřijal strop výstupních tokenů');
}

/** Úvodní věta z kódu vložená do historie a obyčejná odpověď textem. */
async function textAnswer(session: RecordingSession): Promise<void> {
  session.send(message('assistant', 'Dobrý den, tady Bára, AI asistentka firmy Koupelny Vzorek. S čím vám pomůžu?'));
  session.send(message('user', 'Dobrý den, tady Eva Vzorová. Děláte i výměnu vodovodní baterie?'));
  await respond(session, { tool_choice: 'none' });
}

async function toolCall(session: RecordingSession): Promise<void> {
  session.send(message('user', 'Máte ve středu dopoledne volno na výměnu baterie u vany?'));
  const done = await respond(session, { tool_choice: { type: 'function', name: 'free_slots' } });
  const call = done.response.output.find((item: WireEvent) => item.type === 'function_call');
  if (!call) throw new RecordingError('Krok tool-call: odpověď nemá volání nástroje');

  session.step('tool-result');
  session.send({
    type: 'conversation.item.create',
    item: { type: 'function_call_output', call_id: call.call_id, output: JSON.stringify({ free: ['středa 8–10', 'středa 10–12'] }) },
  });
  await respond(session, { tool_choice: 'none' });
}

/** Argumenty, které nejsou platný JSON: volání nástroje utne strop tokenů odpovědi. Jinak je vyvolat neumíme. */
async function cutArguments(session: RecordingSession): Promise<void> {
  session.send(message('user', 'Nechte prosím doslova tento vzkaz: Baterie u vany kape už třetí týden, voda teče i zavřená, '
    + 'uzávěr pod umyvadlem jde ztuha, dlaždice vedle vany je prasklá a spára u sprchového koutu se drolí. Děkuji, Vzorová.'));
  await respond(session, { tool_choice: { type: 'function', name: 'leave_note' }, max_output_tokens: 60 });
}

/** Zrušení uprostřed textu a pak náprava historie na to, co „zaznělo“. */
async function cancelAndShorten(session: RecordingSession): Promise<void> {
  session.send(message('user', 'Popište mi prosím podrobně, nejmíň patnácti větami, jak výměna baterie probíhá.'));
  session.send({ type: 'response.create', response: { tool_choice: 'none' } });
  const responseId = await created(session);
  let deltas = 0;
  const { item_id: itemId } = await session.received((event) => event.type === 'response.output_text.delta' && ++deltas === 3);
  // Odpověď mohla mezitím doběhnout.
  session.send({ type: 'response.cancel', response_id: responseId }, { mayFail: true });
  await finished(session, responseId);

  // Podle dokumentace jde zkrátit jen zvuk; nahrává se, co server udělá s textem.
  session.step('truncate-text');
  await attempt(session, { type: 'conversation.item.truncate', item_id: itemId, content_index: 0, audio_end_ms: 0 },
    (event) => event.type === 'conversation.item.truncated');

  // Náhrada zkrácení: smazat a vložit kratší text, pokud možno pod stejným id.
  session.step('replace-item');
  await attempt(session, { type: 'conversation.item.delete', item_id: itemId }, (event) => event.type === 'conversation.item.deleted');
  await attempt(session, message('assistant', 'Nejdřív zavřeme vodu.', itemId),
    (event) => event.type === 'conversation.item.added' && event.item.id === itemId);
}

async function nothingToCancel(session: RecordingSession): Promise<void> {
  const eventId = session.send({ type: 'response.cancel' }, { mayFail: true });
  await session.received((event) => event.type === 'error' && event.error.event_id === eventId);
}

/** Promluvu volajícího přečte sám model mimo historii hovoru: detekce řeči potřebuje řeč a nahrávku člověka nechceme. */
async function spokenTurn(session: RecordingSession): Promise<void> {
  const reader = await respond(session, {
    conversation: 'none',
    input: [message('user', 'Přečti nahlas přesně tuto větu a nic jiného: Kolik u vás stojí výměna baterie?').item],
    instructions: 'Čteš nahlas česky zadanou větu, bez jediného slova navíc.',
    output_modalities: ['audio'], audio: { output: { format: audioFormat, voice: 'marin' } }, tool_choice: 'none',
  });
  const speech = Buffer.concat(session.events()
    .filter((event) => event.type === 'response.output_audio.delta' && event.response_id === reader.response.id)
    .map((event) => Buffer.from(event.delta, 'base64')));

  session.step('spoken-turn');
  const bytesPerMs = sampleRate * 2 / 1000;
  // Ticho za promluvou, ať detekce řeči pozná její konec.
  const pcm = Buffer.concat([speech, Buffer.alloc(1_500 * bytesPerMs)]);
  const chunk = 100 * bytesPerMs;
  for (let offset = 0; offset < pcm.length; offset += chunk) {
    session.send({ type: 'input_audio_buffer.append', audio: pcm.subarray(offset, offset + chunk).toString('base64') });
  }
  await session.received((event) => event.type.startsWith('conversation.item.input_audio_transcription.')
    && (event.type.endsWith('.completed') || event.type.endsWith('.failed')));
  await finished(session, await created(session));
}

/** Kroky od nejjistějšího: co selže později, nepřipraví nás o to, co už je nahrané. */
const steps: readonly [name: string, run: (session: RecordingSession) => Promise<void>][] = [
  ['configure', configure],
  ['text-answer', textAnswer],
  ['tool-call', toolCall],
  ['cut-arguments', cutArguments],
  ['cancel', cancelAndShorten],
  ['nothing-to-cancel', nothingToCancel],
  ['caller-voice', spokenTurn],
];

export async function play(session: RecordingSession): Promise<void> {
  for (const [name, run] of steps) {
    session.step(name);
    await run(session);
  }
}
