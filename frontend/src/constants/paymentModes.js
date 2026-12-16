import { useSyncExternalStore } from 'react';
import api from '../services/api';

export const PAYMENT_MODES = [
    'ET Gpay',
    'ET Phonepe',
    'ET Paytm',
    'ET Account',
    '8002 Gpay',
    '8002 Phonepe',
    '8002 Paytm',
    'Wati Gpay',
    'Wati Phonepe',
    'Wati Paytm',
    'PG Gateway',
    'Cash'
];

let paymentModes = PAYMENT_MODES;
let paymentModesRequest = null;
const listeners = new Set();

const notifyPaymentModeSubscribers = () => {
    listeners.forEach((listener) => listener());
};

export const refreshPaymentModes = async () => {
    const response = await api.get('/payment_modes/list.php?active_only=1');
    if (!response.data?.success) {
        throw new Error(response.data?.message || 'Unable to load payment modes.');
    }

    const savedModes = (response.data.data?.payment_modes || [])
        .map((item) => String(item.mode_name || '').trim())
        .filter(Boolean);
    paymentModes = [...new Set(savedModes)];
    paymentModesRequest = null;
    notifyPaymentModeSubscribers();
    return paymentModes;
};

const loadPaymentModes = () => {
    if (!paymentModesRequest) {
        paymentModesRequest = refreshPaymentModes().catch((error) => {
            paymentModesRequest = null;
            throw error;
        });
    }
    return paymentModesRequest;
};

const subscribeToPaymentModes = (listener) => {
    listeners.add(listener);
    loadPaymentModes().catch(() => {});
    return () => listeners.delete(listener);
};

export const usePaymentModes = () => useSyncExternalStore(
    subscribeToPaymentModes,
    () => paymentModes,
    () => PAYMENT_MODES
);
