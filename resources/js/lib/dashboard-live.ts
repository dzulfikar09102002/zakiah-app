import {
    HttpTransportType,
    HubConnectionBuilder,
    LogLevel,
} from '@microsoft/signalr';
import type { HubConnection } from '@microsoft/signalr';

export type DashboardLiveConfig = { url: string; token: string } | null;

export type DashboardLivePayload = {
    resync: boolean;
    locations?: number[] | null;
};

type Listener = (payload: DashboardLivePayload) => void;

const listeners = new Set<Listener>();
let connection: HubConnection | null = null;
let connected = false;
let seenEvent = false;
let retryTimer: ReturnType<typeof setTimeout> | null = null;

function emit(payload: DashboardLivePayload) {
    listeners.forEach((fn) => {
        try {
            fn(payload);
        } catch {
            return;
        }
    });
}

function start() {
    if (!connection) return;
    if (retryTimer) clearTimeout(retryTimer);
    connection
        .start()
        .then(() => {
            connected = true;
        })
        .catch(() => {
            connected = false;
            retryTimer = setTimeout(start, 15_000);
        });
}

export function configureDashboardLive(config: DashboardLiveConfig) {
    if (!config || connection || typeof window === 'undefined') return;

    connection = new HubConnectionBuilder()
        .withUrl(config.url, {
            accessTokenFactory: () => config.token,
            withCredentials: false,
            transport:
                HttpTransportType.WebSockets |
                HttpTransportType.ServerSentEvents,
        })
        .withAutomaticReconnect([0, 2_000, 5_000, 10_000, 30_000])
        .configureLogging(LogLevel.None)
        .build();

    connection.on('penjualan', (payload: { locations?: number[] }) => {
        seenEvent = true;
        emit({ resync: false, locations: payload?.locations ?? null });
    });
    connection.onreconnecting(() => {
        connected = false;
    });
    connection.onreconnected(() => {
        connected = true;
        emit({ resync: true, locations: null });
    });
    connection.onclose(() => {
        connected = false;
        retryTimer = setTimeout(start, 15_000);
    });

    start();
}

export function subscribeDashboardLive(fn: Listener) {
    listeners.add(fn);
    return () => {
        listeners.delete(fn);
    };
}

export function dashboardLiveInterval(fallbackMs: number, liveMs: number) {
    return connected && seenEvent ? liveMs : fallbackMs;
}
