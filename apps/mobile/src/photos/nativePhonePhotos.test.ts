import { beforeEach, expect, it, vi } from 'vitest';
import { installNativeProbe } from '@/access/nativeAccess';
import { nativePhonePhotos } from './nativePhonePhotos';

const picker = vi.hoisted(() => ({
  requestCameraPermissionsAsync: vi.fn(),
  launchCameraAsync: vi.fn(),
  launchImageLibraryAsync: vi.fn(),
  getPendingResultAsync: vi.fn(),
  UIImagePickerPreferredAssetRepresentationMode: { Automatic: 'automatic', Compatible: 'compatible', Current: 'current' },
}));
const files = vi.hoisted(() => ({ opened: [] as string[] }));

vi.mock('expo-image-picker', () => picker);
vi.mock('expo-file-system', () => ({
  File: class {
    readonly size = 3;
    constructor(uri: string) {
      files.opened.push(uri);
    }
    bytes = async () => new Uint8Array([1, 2, 3]);
  },
}));

const picked = { canceled: false, assets: [{ uri: 'file:///cache/a.jpg', mimeType: 'image/heic', width: 1, height: 1 }] };
const jpeg = { mediaTypes: 'images', quality: 0.7, preferredAssetRepresentationMode: 'compatible' };

beforeEach(() => {
  vi.resetAllMocks();
  installNativeProbe((name) => name === 'ExponentImagePicker');
});

it('bez nativního modulu telefon fotit neumí a ztracenou fotku nehledá', async () => {
  installNativeProbe(() => false);

  expect(nativePhonePhotos.available()).toBe(false);
  expect(await nativePhonePhotos.recover()).toBeNull();
  expect(picker.getPendingResultAsync).not.toHaveBeenCalled();
});

it('focení si řekne o povolení a pak vyfotí JPEG', async () => {
  picker.requestCameraPermissionsAsync.mockResolvedValue({ granted: true });
  picker.launchCameraAsync.mockResolvedValue(picked);

  expect(await nativePhonePhotos.get('camera')).toEqual({ status: 'photo', photo: { uri: 'file:///cache/a.jpg' } });
  expect(picker.launchCameraAsync).toHaveBeenCalledWith(jpeg);
});

it('bez povolení se fotoaparát neotevře', async () => {
  picker.requestCameraPermissionsAsync.mockResolvedValue({ granted: false });

  expect(await nativePhonePhotos.get('camera')).toEqual({ status: 'denied' });
  expect(picker.launchCameraAsync).not.toHaveBeenCalled();
});

it('galerie o povolení nežádá a systému řekne o JPEG místo HEIC', async () => {
  picker.launchImageLibraryAsync.mockResolvedValue(picked);

  expect(await nativePhonePhotos.get('library')).toEqual({ status: 'photo', photo: { uri: 'file:///cache/a.jpg' } });
  expect(picker.launchImageLibraryAsync).toHaveBeenCalledWith(jpeg);
  expect(picker.requestCameraPermissionsAsync).not.toHaveBeenCalled();
});

it('zrušený výběr je zrušený', async () => {
  picker.launchImageLibraryAsync.mockResolvedValue({ canceled: true, assets: null });

  expect(await nativePhonePhotos.get('library')).toEqual({ status: 'cancelled' });
});

it('fotku z aplikace, kterou Android ukončil, vrátí; chyba, zrušení ani nic fotka není', async () => {
  picker.getPendingResultAsync.mockResolvedValueOnce(picked).mockResolvedValueOnce({ code: 'E', message: 'x' }).mockResolvedValueOnce({ canceled: true, assets: null }).mockResolvedValueOnce(null);

  expect(await nativePhonePhotos.recover()).toEqual({ uri: 'file:///cache/a.jpg' });
  expect(await nativePhonePhotos.recover()).toBeNull();
  expect(await nativePhonePhotos.recover()).toBeNull();
  expect(await nativePhonePhotos.recover()).toBeNull();
});

it('velikost a bajty čte ze souboru fotky', async () => {
  const photo = { uri: 'file:///cache/a.jpg' };

  expect(nativePhonePhotos.size(photo)).toBe(3);
  expect(await nativePhonePhotos.read(photo)).toEqual(new Uint8Array([1, 2, 3]));
  expect(new Set(files.opened)).toEqual(new Set([photo.uri]));
});
