// Intonace Vlasty: srovnávací m4a do data/intonation/, před každou ukázkou název hlasem Zuzana.
// 1 věty vs celek vs stream, 2 ladění prosody, 3 stavba textu (prompt), 4 jiné hlasy s větou s Ř.
import { mkdirSync } from 'node:fs';
import { announce, pcmOf, writeM4a } from '../audio/clip.ts';
import { speakSentences } from '../audio/speak.ts';
import { azureStreamedChars, streamPcm } from '../azure/stream.ts';
import { azureBilledChars, escapeXml, RATE, synthesizeWav, TRIMMED_SILENCE } from '../azure/synthesize.ts';

const reply =
  'Příští středu bohužel volno nemám, pane Řezníčku. Můžu nabídnout čtvrtek devatenáctého listopadu dopoledne, od osmi do dvanácti, nebo pátek odpoledne. Řemeslník to pak ještě potvrdí. Který termín vám vyhovuje?';

const speak = (inner: string, voice = 'cs-CZ-VlastaNeural', lang = false): Promise<Buffer> =>
  synthesizeWav(
    `<speak version="1.0" xmlns="http://www.w3.org/2001/10/synthesis" xmlns:mstts="https://www.w3.org/2001/mstts" xml:lang="cs-CZ"><voice name="${voice}">${lang ? `<lang xml:lang="cs-CZ">${inner}</lang>` : inner}</voice></speak>`,
  ).then(pcmOf);
const whole = (text: string, attrs = `rate="${RATE}"`) => speak(`<prosody ${attrs}>${escapeXml(text)}</prosody>`);

type Sample = [label: string, audio: () => Promise<Buffer>];
const sets: Record<string, Sample[]> = {
  '1-vety-celek-stream': [
    ['po větách, plus patnáct procent', () => speakSentences(reply)],
    ['celý text najednou, plus patnáct', () => whole(reply)],
    ['celý text najednou, bez zrychlení', () => whole(reply, 'rate="+0%"')],
    ['stream', () => streamPcm(reply)],
    ['stream s tempem plus patnáct', () => streamPcm(reply, 12, '+15%')],
  ],
  '2-ladeni-prosody': [
    ['základ, celý text plus patnáct', () => whole(reply)],
    ['širší rozsah výšky', () => whole(reply, `rate="${RATE}" range="+40%"`)],
    ['nižší hlas', () => whole(reply, `rate="${RATE}" pitch="-5%"`)],
    ['po větách, zkrácené ticho na začátku a konci', () => speakSentences(reply, RATE, TRIMMED_SILENCE)],
    ['po větách, zkrácené ticho, bez zrychlení', () => speakSentences(reply, '+0%', TRIMMED_SILENCE)],
    ['celý text, kratší pauzy mezi větami', () => speak(`<mstts:silence type="Sentenceboundary-exact" value="120ms"/><prosody rate="${RATE}">${escapeXml(reply)}</prosody>`)],
    ['plus deset procent', () => whole(reply, 'rate="+10%"')],
    ['plus dvacet procent', () => whole(reply, 'rate="+20%"')],
  ],
  '3-stavba-textu': [
    ['dlouhé souvětí s čárkami', () => whole('Příští středu bohužel volno nemám, ale můžu nabídnout čtvrtek devatenáctého listopadu dopoledne od osmi do dvanácti nebo pátek odpoledne, řemeslník to pak ještě potvrdí, tak který termín vám vyhovuje, pane Řezníčku?')],
    ['krátké věty', () => whole('Příští středu nemám volno. Můžu nabídnout čtvrtek devatenáctého listopadu, od osmi do dvanácti. Nebo pátek odpoledne. Řemeslník to ještě potvrdí. Který termín chcete?')],
    ['krátká první věta, otázka s oslovením', () => whole('Středa bohužel nejde. Můžu nabídnout čtvrtek devatenáctého listopadu dopoledne, nebo pátek odpoledne. Který termín vám vyhovuje, pane Řezníčku?')],
    ['otázka na začátku, vykřičník a tři tečky', () => whole('Středa? Tu bohužel nemám! Ale čtvrtek devatenáctého dopoledne… nebo pátek odpoledne… co vám vyhovuje?')],
  ],
  '4-hlasy-r': [
    ['Vlasta', () => whole(reply)],
    ['Antonín', () => speak(`<prosody rate="${RATE}">${escapeXml(reply)}</prosody>`, 'cs-CZ-AntoninNeural')],
    ['Ava, vícejazyčná', () => speak(escapeXml(reply), 'en-US-AvaMultilingualNeural', true)],
    ['Emma, vícejazyčná', () => speak(escapeXml(reply), 'en-US-EmmaMultilingualNeural', true)],
    ['Seraphina, vícejazyčná', () => speak(escapeXml(reply), 'de-DE-SeraphinaMultilingualNeural', true)],
    ['Nova Turbo, vícejazyčná', () => speak(escapeXml(reply), 'en-US-NovaTurboMultilingualNeural', true)],
  ],
};

const only = process.argv[2];
const dir = new URL('../../data/intonation/', import.meta.url);
mkdirSync(dir, { recursive: true });
for (const [name, samples] of Object.entries(sets)) {
  if (only && !name.startsWith(only)) continue;
  const parts: Buffer[] = [];
  for (const [label, audio] of samples) {
    try {
      const pcm = await audio();
      parts.push(announce(label), pcm);
      console.log(`${name} | ${label} | ${(pcm.length / 32_000).toFixed(2)} s`);
    } catch (error) {
      console.log(`${name} | ${label} | CHYBA ${(error as Error).message.slice(0, 200)}`);
    }
  }
  writeM4a(new URL(`${name}.m4a`, dir).pathname, parts);
}
console.log(`Azure znaky: REST ${azureBilledChars()}, stream ${azureStreamedChars()}`);
