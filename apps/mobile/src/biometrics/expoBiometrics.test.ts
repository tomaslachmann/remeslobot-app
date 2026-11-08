import { beforeEach, describe, expect, it, vi } from 'vitest';
import { expoBiometrics } from './expoBiometrics';

const native = vi.hoisted(() => ({
  platform: { OS: 'ios' },
  hardware: true,
  enrolled: true,
  types: [] as number[],
  result: { success: true } as { success: true } | { success: false; error: string },
  options: [] as object[],
}));

const FINGERPRINT = 1;
const FACIAL_RECOGNITION = 2;

vi.mock('react-native', () => ({ Platform: native.platform }));
vi.mock('expo-local-authentication', () => ({
  AuthenticationType: { FINGERPRINT: 1, FACIAL_RECOGNITION: 2, IRIS: 3 },
  hasHardwareAsync: async () => native.hardware,
  isEnrolledAsync: async () => native.enrolled,
  supportedAuthenticationTypesAsync: async () => native.types,
  authenticateAsync: async (options: object) => {
    native.options.push(options);

    return native.result;
  },
}));

beforeEach(() => {
  Object.assign(native, { hardware: true, enrolled: true, types: [FACIAL_RECOGNITION], result: { success: true }, options: [] });
  native.platform.OS = 'ios';
});

describe('co telefon umí', () => {
  it('bez čtečky biometrika není', async () => {
    native.hardware = false;

    expect(await expoBiometrics.availableKind()).toBeNull();
  });

  it('bez zapsaného obličeje nebo otisku biometrika není', async () => {
    native.enrolled = false;

    expect(await expoBiometrics.availableKind()).toBeNull();
  });

  it('iPhone s rozpoznáním obličeje je Face ID', async () => {
    expect(await expoBiometrics.availableKind()).toBe('faceId');
  });

  it('iPhone s Touch ID je otisk', async () => {
    native.types = [FINGERPRINT];

    expect(await expoBiometrics.availableKind()).toBe('fingerprint');
  });

  it('Android je otisk, i když umí rozpoznat obličej', async () => {
    native.platform.OS = 'android';
    native.types = [FINGERPRINT, FACIAL_RECOGNITION];

    expect(await expoBiometrics.availableKind()).toBe('fingerprint');
  });
});

describe('výsledek ověření', () => {
  it('úspěch je úspěch', async () => {
    expect(await expoBiometrics.authenticate()).toBe('success');
  });

  it.each(['user_cancel', 'system_cancel', 'lockout', 'authentication_failed', 'app_cancel', 'kod_ktery_knihovna_teprve_prida'])('%s nechá zamčeno a jde zkusit znovu', async (error) => {
    native.result = { success: false, error };

    expect(await expoBiometrics.authenticate()).toBe('failed');
  });

  it.each(['not_enrolled', 'not_available', 'passcode_not_set'])('%s znamená, že biometrika nejde použít', async (error) => {
    native.result = { success: false, error };

    expect(await expoBiometrics.authenticate()).toBe('unavailable');
  });

  it('nechá systém nabídnout kód telefonu po neúspěšných pokusech', async () => {
    await expoBiometrics.authenticate();

    expect(native.options).toHaveLength(1);
    expect(native.options[0]).not.toHaveProperty('disableDeviceFallback', true);
  });
});
