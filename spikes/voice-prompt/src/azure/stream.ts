// Vlasta přes input text streaming (v2 WebSocket, SDK TextStream) jako `azure=stream` ve voice-s2s:
// syntetizér a požadavek z jeho speech-sdk.ts (SDK jen pro čtení z worktree spike-18). Text se posílá
// po kouscích jako delty modelu. `rate` zkouší vlastnost SpeechSynthesisRequest.rate z reference JS SDK
// (dokumentace u text streamingu tempo neuvádí a SSML tam nejde).
import { openStreamingSynthesizer, textStreamRequest } from '../../../voice-s2s/src/speech/azure/speech-sdk.ts';

let streamedChars = 0;
export const azureStreamedChars = (): number => streamedChars;

export async function streamPcm(text: string, chunk = 12, rate?: string): Promise<Buffer> {
  const synthesizer = await openStreamingSynthesizer();
  const request = textStreamRequest();
  if (rate !== undefined) request.rate = rate;
  const parts: Buffer[] = [];
  synthesizer.synthesizing = (_sender: unknown, event: any) => parts.push(Buffer.from(event.result.audioData));
  const done = new Promise<void>((resolve, reject) => synthesizer.speakAsync(request, () => resolve(), (error: string) => reject(new Error(error))));
  for (let at = 0; at < text.length; at += chunk) {
    request.inputStream.write(text.slice(at, at + chunk));
    await new Promise((resolve) => setTimeout(resolve, 30));
  }
  request.inputStream.close();
  await done;
  synthesizer.close();
  streamedChars += text.length;
  return Buffer.concat(parts);
}
