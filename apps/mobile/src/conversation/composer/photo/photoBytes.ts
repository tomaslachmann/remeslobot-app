import type { Rejection } from '@/api/rejection';
import { MAX_PHOTO_BYTES, type PhonePhoto, type PhonePhotos } from '@/photos/PhonePhotos';
import { photoTexts } from './photoTexts';

const rejection = (code: string, message: string): Rejection => ({ code, message, retryAfter: null });

/**
 * Bajty fotky k odeslání. Moc velkou odmítne dřív, než ji načte a nechá minutu nahrávat; kód je stejný jako ze serveru.
 * Fotka, kterou systém mezitím z mezipaměti smazal, přečíst nejde. Obojí vyhodí `Rejection`.
 */
export async function photoBytes(photos: PhonePhotos, photo: PhonePhoto): Promise<Uint8Array> {
  const read = async () => (photos.size(photo) > MAX_PHOTO_BYTES ? null : photos.read(photo));
  const bytes = await read().catch((error: unknown) => {
    console.warn('Fotku nejde přečíst', error);
    throw rejection('photo_unreadable', photoTexts.unreadable);
  });
  if (bytes === null) throw rejection('file_too_large', photoTexts.tooLarge);

  return bytes;
}
