/** Base URL of the PHP API gateway. Empty = same origin (/api via the Vite dev proxy). */
export const API_BASE_URL = (import.meta.env.VITE_API_BASE_URL ?? '').replace(/\/+$/, '');

/** All clinic date-times from the API are in this timezone (no suffix in the JSON). */
export const CLINIC_TIME_ZONE = 'Asia/Singapore';

/** Abort a request that takes longer than this. */
export const REQUEST_TIMEOUT_MS = 15_000;

/** How often dashboard lists refresh themselves (the API has no push channel). */
export const POLL_INTERVAL_MS = 60_000;

/** Currency used when formatting money (the API sends plain numbers). */
export const CURRENCY = 'SGD';
export const LOCALE = 'en-SG';
