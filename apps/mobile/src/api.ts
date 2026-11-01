import { Platform } from 'react-native';
import { createApiClient } from '@remeslobot/contracts';

// Android emulátor vidí počítač na 10.0.2.2. Na zařízení nastav EXPO_PUBLIC_API_URL.
const fallbackUrl = Platform.OS === 'android' ? 'http://10.0.2.2:8000/api' : 'http://localhost:8000/api';

export const api = createApiClient(process.env.EXPO_PUBLIC_API_URL || fallbackUrl);

export async function isApiHealthy(): Promise<boolean> {
  try {
    const { data } = await api.GET('/health');
    return data?.status === 'ok';
  } catch {
    return false;
  }
}
