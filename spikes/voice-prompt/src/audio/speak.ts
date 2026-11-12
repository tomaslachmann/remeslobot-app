// Text Báry Vlastou tak, jak to dělá hybrid ve voice-s2s (`azure=sentence`): věty podle SentenceChunker
// z voice-latency, každá věta samostatný REST požadavek se SSML a tempem, PCM za sebou bez mezer.
import { SentenceChunker } from '../../../voice-latency/src/reply/model/sentences.ts';
import { escapeXml, RATE, synthesizeWav, wrapSsml } from '../azure/synthesize.ts';
import { pcmOf } from './clip.ts';

export function sentencesOf(text: string): string[] {
  const chunker = new SentenceChunker();
  const done = chunker.push(text);
  const rest = chunker.flush();
  return rest === null ? done : [...done, rest];
}

/** `fragment` = hotový obsah <prosody> (escapovaný text, případně s povolenými značkami SSML). */
export async function speakFragments(fragments: string[], rate = RATE, silence = ''): Promise<Buffer> {
  const parts: Buffer[] = [];
  for (const fragment of fragments) parts.push(pcmOf(await synthesizeWav(wrapSsml(fragment, rate, silence))));
  return Buffer.concat(parts);
}

export const speakSentences = (text: string, rate = RATE, silence = ''): Promise<Buffer> => speakFragments(sentencesOf(text).map(escapeXml), rate, silence);
