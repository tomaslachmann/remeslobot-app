import type { RecordedLine } from './session.ts';

type Case = { name: string; required: boolean; seen(lines: readonly RecordedLine[]): boolean };

const inStep = (step: string, match: (event: any) => boolean) => (lines: readonly RecordedLine[]) =>
  lines.some((line) => {
    if (line.dir !== 'in' || line.step !== step) return false;
    try {
      return match(line.event);
    } catch {
      // Událost v jiném tvaru, než čekáme, případ nepokrývá.
      return false;
    }
  });
const done = (event: any, status: string) => event.type === 'response.done' && event.response.status === status;
const outputs = (event: any): string[] => event.response.output.map((item: any) => item.type);

function isJson(text: string): boolean {
  try {
    JSON.parse(text);
    return true;
  } catch {
    return false;
  }
}

/** Co má nahrávka obsahovat, aby stačila kontraktovým testům adaptéru (#251). */
const cases: readonly Case[] = [
  { name: 'odpověď textem', required: true, seen: inStep('text-answer', (event) => done(event, 'completed') && outputs(event).includes('message')) },
  { name: 'odpověď jen s voláním nástroje', required: true, seen: inStep('tool-call', (event) => done(event, 'completed') && outputs(event).every((type) => type === 'function_call')) },
  { name: 'průběh argumentů nástroje', required: true, seen: inStep('tool-call', (event) => event.type === 'response.function_call_arguments.delta') },
  { name: 'odpověď po výsledku nástroje', required: true, seen: inStep('tool-result', (event) => done(event, 'completed') && outputs(event).includes('message')) },
  // Strop tokenů může padnout ještě před argumenty; běh kvůli tomu neopakujeme.
  { name: 'neplatné argumenty nástroje', required: false, seen: inStep('cut-arguments', (event) => event.type === 'response.function_call_arguments.done' && !isJson(event.arguments)) },
  { name: 'zrušená odpověď', required: true, seen: inStep('cancel', (event) => done(event, 'cancelled')) },
  { name: 'pokus o zkrácení textu', required: true, seen: inStep('truncate-text', (event) => ['conversation.item.truncated', 'error'].includes(event.type)) },
  { name: 'chyba „není co zrušit“', required: true, seen: inStep('nothing-to-cancel', (event) => event.type === 'error') },
  { name: 'začátek řeči', required: true, seen: inStep('spoken-turn', (event) => event.type === 'input_audio_buffer.speech_started') },
  { name: 'konec řeči', required: true, seen: inStep('spoken-turn', (event) => event.type === 'input_audio_buffer.speech_stopped') },
  { name: 'přepis volajícího', required: true, seen: inStep('spoken-turn', (event) => event.type === 'conversation.item.input_audio_transcription.completed') },
];

export function coverage(lines: readonly RecordedLine[]): { name: string; required: boolean; seen: boolean }[] {
  return cases.map(({ name, required, seen }) => ({ name, required, seen: seen(lines) }));
}
