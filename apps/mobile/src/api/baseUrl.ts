import { Platform } from 'react-native';

// Android emulátor vidí počítač na 10.0.2.2. Na zařízení nastav EXPO_PUBLIC_API_URL.
const fallbackUrl = Platform.OS === 'android' ? 'http://10.0.2.2:8000/api' : 'http://localhost:8000/api';

export const apiBaseUrl = process.env.EXPO_PUBLIC_API_URL || fallbackUrl;
