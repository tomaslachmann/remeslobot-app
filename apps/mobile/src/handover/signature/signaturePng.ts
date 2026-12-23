import { STROKE_WIDTH, type Signature, type Stroke } from '@/ui/controls/signaturePad/strokes';

/** Šířka obrázku podpisu v pixelech; výška drží poměr stran plochy. V PDF je podpis ostrý i zvětšený. */
export const SIGNATURE_IMAGE_WIDTH = 1000;

/** Černobílý obrázek: řádky bitů, 1 = papír, 0 = inkoust (PNG, odstíny šedi s hloubkou 1 bit). */
type Bitmap = { readonly width: number; readonly height: number; readonly rowBytes: number; readonly bits: Uint8Array };

function blankBitmap(width: number, height: number): Bitmap {
  const rowBytes = Math.ceil(width / 8);

  return { width, height, rowBytes, bits: new Uint8Array(rowBytes * height).fill(0xff) };
}

/** Čtverec vzdálenosti bodu od úsečky; úsečka nulové délky je bod. */
function distanceSquared(px: number, py: number, ax: number, ay: number, bx: number, by: number): number {
  const dx = bx - ax;
  const dy = by - ay;
  const length = dx * dx + dy * dy;
  const along = length === 0 ? 0 : Math.min(1, Math.max(0, ((px - ax) * dx + (py - ay) * dy) / length));
  const nx = ax + along * dx - px;
  const ny = ay + along * dy - py;

  return nx * nx + ny * ny;
}

/** Začerní pixely do vzdálenosti `radius` od úsečky; prochází jen obdélník kolem ní. */
function inkSegment(bitmap: Bitmap, ax: number, ay: number, bx: number, by: number, radius: number) {
  const left = Math.max(0, Math.floor(Math.min(ax, bx) - radius));
  const right = Math.min(bitmap.width - 1, Math.ceil(Math.max(ax, bx) + radius));
  const top = Math.max(0, Math.floor(Math.min(ay, by) - radius));
  const bottom = Math.min(bitmap.height - 1, Math.ceil(Math.max(ay, by) + radius));
  for (let y = top; y <= bottom; y++) {
    for (let x = left; x <= right; x++) {
      if (distanceSquared(x + 0.5, y + 0.5, ax, ay, bx, by) <= radius * radius) {
        const index = y * bitmap.rowBytes + (x >> 3);
        bitmap.bits[index] = (bitmap.bits[index] ?? 0) & ~(0x80 >> (x & 7));
      }
    }
  }
}

function inkStroke(bitmap: Bitmap, stroke: Stroke, scale: number) {
  const radius = Math.max(1, (STROKE_WIDTH * scale) / 2);
  stroke.forEach((point, index) => {
    const next = stroke[index + 1] ?? point;
    if (index === 0 || index < stroke.length - 1) inkSegment(bitmap, point.x * scale, point.y * scale, next.x * scale, next.y * scale, radius);
  });
}

const crcTable = Uint32Array.from({ length: 256 }, (_, n) => {
  let c = n;
  for (let k = 0; k < 8; k++) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1;

  return c >>> 0;
});

function crc32(bytes: Uint8Array): number {
  let crc = 0xffffffff;
  for (const byte of bytes) crc = (crcTable[(crc ^ byte) & 0xff] ?? 0) ^ (crc >>> 8);

  return (crc ^ 0xffffffff) >>> 0;
}

function adler32(bytes: Uint8Array): number {
  let a = 1;
  let b = 0;
  for (const byte of bytes) {
    a = (a + byte) % 65521;
    b = (b + a) % 65521;
  }

  return ((b << 16) | a) >>> 0;
}

const uint32 = (value: number) => [(value >>> 24) & 0xff, (value >>> 16) & 0xff, (value >>> 8) & 0xff, value & 0xff];

const ascii = (text: string) => Array.from(text, (char) => char.charCodeAt(0));

function concat(parts: readonly ArrayLike<number>[]): Uint8Array {
  const bytes = new Uint8Array(parts.reduce((total, part) => total + part.length, 0));
  let offset = 0;
  for (const part of parts) {
    bytes.set(part, offset);
    offset += part.length;
  }

  return bytes;
}

/** Kus PNG: délka dat, druh, data a kontrolní součet druhu s daty. */
function chunk(type: string, data: Uint8Array): Uint8Array {
  const typed = concat([ascii(type), data]);

  return concat([uint32(data.length), typed, uint32(crc32(typed))]);
}

/** Největší nekomprimovaný blok proudu deflate. */
const STORED_BLOCK = 0xffff;

/** Proud zlib bez komprese (bloky „stored“): podpis má desítky kB a knihovnu na kompresi aplikace nemá. */
function zlibStored(data: Uint8Array): Uint8Array {
  const parts: ArrayLike<number>[] = [[0x78, 0x01]];
  for (let offset = 0; offset < data.length || offset === 0; offset += STORED_BLOCK) {
    const block = data.subarray(offset, offset + STORED_BLOCK);
    const last = offset + STORED_BLOCK >= data.length ? 1 : 0;
    parts.push([last, block.length & 0xff, block.length >>> 8, ~block.length & 0xff, (~block.length >>> 8) & 0xff], block);
  }
  parts.push(uint32(adler32(data)));

  return concat(parts);
}

const PNG_HEADER = [0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a];

function encodePng({ width, height, rowBytes, bits }: Bitmap): Uint8Array {
  // Každý řádek začíná bajtem filtru (0 = bez filtru).
  const rows = new Uint8Array((rowBytes + 1) * height);
  for (let y = 0; y < height; y++) rows.set(bits.subarray(y * rowBytes, (y + 1) * rowBytes), y * (rowBytes + 1) + 1);
  const header = Uint8Array.from([...uint32(width), ...uint32(height), 1, 0, 0, 0, 0]);

  return concat([PNG_HEADER, chunk('IHDR', header), chunk('IDAT', zlibStored(rows)), chunk('IEND', new Uint8Array(0))]);
}

/**
 * Podpis prstem jako obrázek PNG pro server (#280): černé tahy na bílé, šířka {@link SIGNATURE_IMAGE_WIDTH} a výška
 * v poměru plochy, na které podpis vznikl. Tytéž tahy dají vždy tytéž bajty, takže opakování po výpadku sítě
 * nese stejné tělo pod stejným idempotenčním klíčem. Kreslí se v čistém TypeScriptu: aplikace nemá knihovnu
 * na snímek obrazovky ani na obrázky a novou závislost kvůli podpisu nepřidává.
 */
export function signaturePng({ width, height, strokes }: Signature): Uint8Array {
  if (width <= 0 || height <= 0) throw new Error('Podpis bez rozměru plochy nejde převést na obrázek.');
  const scale = SIGNATURE_IMAGE_WIDTH / width;
  const bitmap = blankBitmap(SIGNATURE_IMAGE_WIDTH, Math.max(1, Math.round(height * scale)));
  for (const stroke of strokes) inkStroke(bitmap, stroke, scale);

  return encodePng(bitmap);
}
