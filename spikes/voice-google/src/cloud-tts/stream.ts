// StreamingSynthesize přes gRPC (`texttospeech.googleapis.com:443`), proto z googleapis (proto/SOURCE.md).
// Bearer token ze servisního účtu; první zpráva je konfigurace, pak text, nakonec half-close (Gemini TTS začne
// syntetizovat až po něm). Výstup: headerless LINEAR16 24 kHz po kouscích, jak přicházejí.
import * as grpc from '@grpc/grpc-js';
import * as protoLoader from '@grpc/proto-loader';
import { fileURLToPath } from 'node:url';
import { accessToken, cloudProjectId } from './auth.ts';
import type { CloudTtsRequest } from './synthesize.ts';

const PROTO_ROOT = fileURLToPath(new URL('../../proto/', import.meta.url));
const definition = protoLoader.loadSync('google/cloud/texttospeech/v1/cloud_tts.proto', { includeDirs: [PROTO_ROOT], keepCase: false, defaults: false });
const loaded = grpc.loadPackageDefinition(definition) as unknown as { google: { cloud: { texttospeech: { v1: { TextToSpeech: grpc.ServiceClientConstructor } } } } };
const TextToSpeech = loaded.google.cloud.texttospeech.v1.TextToSpeech;

let client: grpc.Client | null = null;
const channel = () => (client ??= new TextToSpeech('texttospeech.googleapis.com:443', grpc.credentials.createSsl()));

export type StreamResult = { chunks: Buffer[]; firstByteMs: number; totalMs: number; rate: number };

/** Jeden streamovaný požadavek: celý text v jedné zprávě (nebo po částech `parts`), měří první zvuk a celek. */
export async function cloudStream(request: CloudTtsRequest, parts: string[] = [request.text]): Promise<StreamResult> {
  const metadata = new grpc.Metadata();
  metadata.set('authorization', `Bearer ${await accessToken()}`);
  metadata.set('x-goog-user-project', cloudProjectId());
  const rate = request.rate ?? 24_000;
  const call = (channel() as unknown as { streamingSynthesize: (metadata: grpc.Metadata) => grpc.ClientDuplexStream<unknown, { audioContent: Buffer }> }).streamingSynthesize(metadata);
  const start = Date.now();
  const chunks: Buffer[] = [];
  let firstByteMs = 0;
  const done = new Promise<StreamResult>((resolve, reject) => {
    call.on('data', (message: { audioContent: Buffer }) => {
      if (message.audioContent.length === 0) return;
      firstByteMs ||= Date.now() - start;
      chunks.push(Buffer.from(message.audioContent));
    });
    call.on('error', (error: Error) => reject(error));
    call.on('end', () => resolve({ chunks, firstByteMs, totalMs: Date.now() - start, rate }));
  });
  call.write({ streamingConfig: { voice: { languageCode: request.languageCode ?? 'cs-CZ', name: request.voice, ...(request.model === undefined ? {} : { modelName: request.model }) }, streamingAudioConfig: { audioEncoding: 'PCM', sampleRateHertz: rate, ...(request.speakingRate === undefined ? {} : { speakingRate: request.speakingRate }) } } });
  parts.forEach((text, index) => call.write({ input: { text, ...(index === 0 && request.prompt !== undefined ? { prompt: request.prompt } : {}) } }));
  call.end();
  return done;
}

export const closeStreamChannel = (): void => {
  client?.close();
  client = null;
};
