import { createApiClient } from '@remeslobot/contracts';

export const api = createApiClient(process.env.EXPO_PUBLIC_API_URL ?? 'http://localhost:8000/api');

export async function isApiHealthy(): Promise<boolean> {
  const { data } = await api.GET('/health');
  return data?.status === 'ok';
}
