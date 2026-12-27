import { File } from 'expo-file-system';
import type { ImagePickerOptions, ImagePickerResult } from 'expo-image-picker';
import { nativeAccess } from '@/access/nativeAccess';
import type { PhonePhoto, PhonePhotos, PhotoOrigin, PhotoOutcome } from './PhonePhotos';

/** Balíček se načte až při použití: bez nativního modulu by jeho import shodil aplikaci ({@link nativeAccess}). */
const picker = () => import('expo-image-picker');

const camera = nativeAccess('ExponentImagePicker', async () => (await picker()).requestCameraPermissionsAsync());

/** Kvalita pod 1 dá z HEIC i z fotoaparátu JPEG a fotku zmenší na jednotky MB; účtenka zůstane čitelná. */
const QUALITY = 0.7;

/**
 * Jedna fotka, obvykle jako JPEG (snímek obrazovky zůstane PNG). Android ji s kvalitou pod 1 překóduje sám. iOS nechá HEIC z galerie, jak je, i s nižší kvalitou,
 * proto si o JPEG řekneme systému (`Compatible`); jiný formát server pozná z obsahu.
 */
const options = async (): Promise<ImagePickerOptions> => ({
  mediaTypes: 'images',
  quality: QUALITY,
  preferredAssetRepresentationMode: (await picker()).UIImagePickerPreferredAssetRepresentationMode.Compatible,
});

const photoOf = (result: ImagePickerResult): PhonePhoto | null => {
  const asset = result.canceled ? undefined : result.assets[0];

  return asset === undefined ? null : { uri: asset.uri };
};

/** Jak se fotka z každého místa získá; `null` = telefon to nepovolil. Galerie povolení nechce: aplikace dostane jen to, co člověk vybere. */
const launch: Readonly<Record<PhotoOrigin, () => Promise<ImagePickerResult | null>>> = {
  camera: async () => ((await camera.request()) === 'granted' ? (await picker()).launchCameraAsync(await options()) : null),
  library: async () => (await picker()).launchImageLibraryAsync(await options()),
};

/** Fotoaparát a galerie přes `expo-image-picker`, bajty přes `expo-file-system` (Expo SDK 58). */
export const nativePhonePhotos: PhonePhotos = {
  available: camera.available,
  async get(origin): Promise<PhotoOutcome> {
    const result = await launch[origin]();
    if (result === null) return { status: 'denied' };
    const photo = photoOf(result);

    return photo === null ? { status: 'cancelled' } : { status: 'photo', photo };
  },
  async recover() {
    if (!camera.available()) return null;
    const result = await (await picker()).getPendingResultAsync();

    return result === null || 'code' in result ? null : photoOf(result);
  },
  size: ({ uri }) => new File(uri).size,
  read: ({ uri }) => new File(uri).bytes(),
};
