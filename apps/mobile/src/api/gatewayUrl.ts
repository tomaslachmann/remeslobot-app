import { Platform } from 'react-native';

// Android emulátor vidí počítač na 10.0.2.2. Na zařízení nastav EXPO_PUBLIC_GATEWAY_URL.
const fallbackUrl = Platform.OS === 'android' ? 'ws://10.0.2.2:8080' : 'ws://localhost:8080';

/** Adresa gateway pro WebSocket aplikací (#219). */
export const gatewayUrl = process.env.EXPO_PUBLIC_GATEWAY_URL || fallbackUrl;
