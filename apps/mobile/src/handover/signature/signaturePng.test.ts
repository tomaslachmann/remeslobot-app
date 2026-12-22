import { crc32, inflateSync } from 'node:zlib';
import { expect, it } from 'vitest';
import type { Signature } from '@/ui/controls/signaturePad/strokes';
import { SIGNATURE_IMAGE_WIDTH, signaturePng } from './signaturePng';

/** Plocha 500 × 200 bodů: obrázek je dvakrát větší. */
const signature: Signature = {
  width: 500,
  height: 200,
  strokes: [
    [
      { x: 50, y: 100 },
      { x: 250, y: 100 },
    ],
    [{ x: 400, y: 50 }],
  ],
};

type Chunk = { type: string; data: Uint8Array; crcOk: boolean };

/** Rozebere PNG na kusy a ověří jejich kontrolní součty nezávislou implementací (zlib z Node). */
function chunksOf(png: Uint8Array): Chunk[] {
  const view = new DataView(png.buffer, png.byteOffset, png.byteLength);
  const chunks: Chunk[] = [];
  for (let offset = 8; offset < png.length; ) {
    const length = view.getUint32(offset);
    const typed = png.subarray(offset + 4, offset + 8 + length);
    chunks.push({ type: String.fromCharCode(...typed.subarray(0, 4)), data: typed.subarray(4), crcOk: crc32(typed) === view.getUint32(offset + 8 + length) });
    offset += 12 + length;
  }

  return chunks;
}

/** Obrázek zpátky na pixely: `true` = inkoust. */
function decode(png: Uint8Array) {
  const chunks = chunksOf(png);
  const header = chunks.find((chunk) => chunk.type === 'IHDR')?.data ?? new Uint8Array(13);
  const view = new DataView(header.buffer, header.byteOffset, header.byteLength);
  const [width, height] = [view.getUint32(0), view.getUint32(4)];
  const rows = inflateSync(chunks.find((chunk) => chunk.type === 'IDAT')?.data ?? new Uint8Array(0));
  const rowBytes = Math.ceil(width / 8) + 1;
  const inkAt = (x: number, y: number) => ((rows[y * rowBytes + 1 + (x >> 3)] ?? 0xff) & (0x80 >> (x & 7))) === 0;

  return { chunks, width, height, bitDepth: header[8], colorType: header[9], rowsLength: rows.length, rowBytes, inkAt };
}

it('podpis je platné PNG: hlavička, kusy s dobrým kontrolním součtem a rozbalitelná data', () => {
  const png = signaturePng(signature);
  const image = decode(png);

  expect([...png.subarray(0, 8)]).toEqual([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]);
  expect(image.chunks.map((chunk) => chunk.type)).toEqual(['IHDR', 'IDAT', 'IEND']);
  expect(image.chunks.every((chunk) => chunk.crcOk)).toBe(true);
  expect([image.bitDepth, image.colorType]).toEqual([1, 0]);
  expect(image.rowsLength).toBe(image.rowBytes * image.height);
});

it('obrázek má pevnou šířku a výšku v poměru plochy', () => {
  const image = decode(signaturePng(signature));

  expect([image.width, image.height]).toEqual([SIGNATURE_IMAGE_WIDTH, 400]);
});

it('tahy jsou černé na bílé: čára, tečka i tloušťka čáry, okolí zůstane bílé', () => {
  const { inkAt } = decode(signaturePng(signature));

  expect(inkAt(300, 200)).toBe(true);
  expect(inkAt(100, 200)).toBe(true);
  expect(inkAt(500, 200)).toBe(true);
  // Čára 3 body je v obrázku 6 pixelů: 2 pixely od osy inkoust, 5 pixelů už papír.
  expect(inkAt(300, 202)).toBe(true);
  expect(inkAt(300, 205)).toBe(false);
  expect(inkAt(800, 100)).toBe(true);
  expect(inkAt(0, 0)).toBe(false);
  expect(inkAt(600, 200)).toBe(false);
  expect(inkAt(999, 399)).toBe(false);
});

it('tytéž tahy dají tytéž bajty, jiné tahy jiné', () => {
  const again = signaturePng({ ...signature, strokes: signature.strokes.map((stroke) => [...stroke]) });
  const other = signaturePng({ ...signature, strokes: signature.strokes.slice(0, 1) });

  expect(again).toEqual(signaturePng(signature));
  expect(other).not.toEqual(signaturePng(signature));
});

it('tah mimo plochu obrázek nerozbije', () => {
  const { inkAt } = decode(signaturePng({ width: 500, height: 200, strokes: [[{ x: -50, y: 100 }, { x: 600, y: 100 }]] }));

  expect(inkAt(500, 200)).toBe(true);
});

it('velký podpis se rozdělí do víc bloků a pořád jde rozbalit', () => {
  const tall = decode(signaturePng({ width: 300, height: 300, strokes: [[{ x: 0, y: 0 }, { x: 300, y: 300 }]] }));

  expect(tall.rowsLength).toBeGreaterThan(0xffff);
  expect(tall.inkAt(500, 500)).toBe(true);
});

it('podpis bez rozměru plochy převést nejde', () => {
  expect(() => signaturePng({ width: 0, height: 0, strokes: [] })).toThrow();
});
