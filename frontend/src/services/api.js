import axios from 'axios';
import { showGlobalError } from '../context/ErrorContext';

const api = axios.create({
    // baseURL: import.meta.env.VITE_API_URL,
    baseURL: 'http://localhost:8000/api',
    headers: {
        'Content-Type': 'application/json'
    }
});

const getInactivityTimeoutMs = () => {
    try {
        const user = JSON.parse(localStorage.getItem('user') || 'null');
        const seconds = Number(user?.inactivity_timeout_seconds);
        return Number.isFinite(seconds) && seconds > 0 ? seconds * 1000 : 15 * 60 * 1000;
    } catch {
        return 15 * 60 * 1000;
    }
};

api.interceptors.request.use(
    (config) => {
        const token = localStorage.getItem('token');
        const authorization = config.headers?.Authorization ?? config.headers?.authorization;
        if (token && !authorization) {
            config.headers['Authorization'] = `Bearer ${token}`;
        }
        return config;
    },
    (error) => {
        return Promise.reject(error);
    }
);

api.interceptors.response.use(
    (response) => {
        // If HTTP 200 response contains success: false and a message, trigger global error modal unless suppressed
        if (response.data && response.data.success === false && response.data.message && !response.config?.skipGlobalError) {
            showGlobalError(response.data.message);
        }
        return response;
    },
    (error) => {
        const status = error.response?.status;
        const isUnauthorized = status === 401;
        const isForbidden = status === 403;
        const isLoginRequest = error.config?.url?.includes('/auth/login.php');
        const isAlreadyOnLoginPage = window.location.pathname === '/login';
        const requestAuthorization = error.config?.headers?.Authorization ?? error.config?.headers?.authorization;
        const requestToken = requestAuthorization?.replace(/^Bearer\s+/i, '');
        const currentToken = localStorage.getItem('token');
        const requestUsesCurrentSession = requestToken ? requestToken === currentToken : !currentToken;

        if (isUnauthorized && !isLoginRequest && !isAlreadyOnLoginPage
            && !error.config?.skipAuthLogout && requestUsesCurrentSession) {
            const isInactivityResponse = error.response?.data?.message?.toLowerCase().includes('inactivity');
            const sharedActivityAt = Number(localStorage.getItem('authLastMeaningfulActivity'));
            const hasRecentSharedActivity = Number.isFinite(sharedActivityAt)
                && Date.now() - sharedActivityAt < getInactivityTimeoutMs();
            if (isInactivityResponse && hasRecentSharedActivity) {
                return Promise.reject(error);
            }
            const inactivityMessage = isInactivityResponse
                ? 'Your session expired due to inactivity. Please log in again.'
                : '';
            sessionStorage.setItem('authLogoutMessage', inactivityMessage);
            const identity = (() => {
                try {
                    const encodedPayload = (requestToken || '').split('.')[1].replace(/-/g, '+').replace(/_/g, '/');
                    const binaryPayload = atob(encodedPayload);
                    const bytes = Uint8Array.from(binaryPayload, (character) => character.charCodeAt(0));
                    const payload = JSON.parse(new TextDecoder().decode(bytes));
                    return { userId: payload.user_id, sessionId: payload.sid };
                } catch {
                    return {};
                }
            })();
            localStorage.setItem('authSessionEnded', JSON.stringify({
                at: Date.now(),
                reason: isInactivityResponse ? 'inactivity' : 'invalid',
                message: inactivityMessage,
                ...identity
            }));
            if (localStorage.getItem('token') === currentToken) {
                localStorage.removeItem('token');
            }
            localStorage.removeItem('user');
            localStorage.removeItem('permissions');
            localStorage.removeItem('authLastMeaningfulActivity');
            window.location.href = '/login';
            return Promise.reject(error);
        }

        if (isForbidden && !isAlreadyOnLoginPage) {
            const current = window.location.pathname;
            if (!current.includes('/settings/') && !current.includes('/stock') && !current.includes('/outward') && !current.includes('/inward') && !current.includes('/dashboard') && !current.includes('/support') && !current.includes('/crm/my-installations')) {
                window.location.href = '/dashboard';
            }
        }

        // Show global error modal for API error responses if not explicitly suppressed
        const errorMessage = error.response?.data?.message || error.response?.data?.error || error.message;
        if (errorMessage && !error.config?.skipGlobalError && !isUnauthorized && !isForbidden) {
            showGlobalError(errorMessage);
        }

        return Promise.reject(error);
    }
);

export default api;
