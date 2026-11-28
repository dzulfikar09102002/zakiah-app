import {
    HttpTransportType,
    HubConnectionBuilder,
    HubConnectionState,
    LogLevel,
} from '@microsoft/signalr';
import type { HubConnection } from '@microsoft/signalr';

export type OpnameLiveConfig = { url: string; token: string } | null;

export type OpnameLiveItem = {
    product_id: number;
    name: string;
    barcode: string | null;
    sku: string | null;
    unit_name: string | null;
    counted: number;
    last_id: number;
};

export type OpnameLiveEmployee = {
    employee_id: number;
    name: string;
    qty: number;
    v: number;
};

export type OpnameLiveEvent = {
    status: boolean;
    items: OpnameLiveItem[];
    employees: OpnameLiveEmployee[];
};

type Handlers = {
    onEvent: (event: OpnameLiveEvent) => void;
    /** Tersambung (pertama kali atau setelah putus): ambil ulang supaya tidak ada yang terlewat. */
    onConnected: () => void;
    onLiveChange: (live: boolean) => void;
};

/**
 * Satu koneksi ke hub /hubs/opname NewZakicaPOS untuk satu sesi SO.
 * Mengembalikan fungsi untuk menutup koneksi.
 */
export function connectOpnameLive(
    config: NonNullable<OpnameLiveConfig>,
    handlers: Handlers,
): () => void {
    let stopped = false;
    let retryTimer: ReturnType<typeof setTimeout> | null = null;
    let attempt = 0;

    const connection: HubConnection = new HubConnectionBuilder()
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

    connection.on('opname', (event: OpnameLiveEvent) => {
        handlers.onEvent({
            status: !!event?.status,
            items: event?.items ?? [],
            employees: event?.employees ?? [],
        });
    });
    connection.onreconnecting(() => handlers.onLiveChange(false));
    connection.onreconnected(() => {
        handlers.onLiveChange(true);
        handlers.onConnected();
    });
    connection.onclose(() => {
        handlers.onLiveChange(false);
        schedule();
    });

    function schedule() {
        if (stopped) return;
        if (retryTimer) clearTimeout(retryTimer);
        const delay = Math.min(30_000, 3_000 * 2 ** Math.min(attempt, 4));
        attempt += 1;
        retryTimer = setTimeout(start, delay);
    }

    function start() {
        if (stopped || connection.state !== HubConnectionState.Disconnected) {
            return;
        }

        connection
            .start()
            .then(() => {
                if (stopped) {
                    void connection.stop();

                    return;
                }

                attempt = 0;
                handlers.onLiveChange(true);
                handlers.onConnected();
            })
            .catch(() => {
                handlers.onLiveChange(false);
                schedule();
            });
    }

    start();

    return () => {
        stopped = true;
        if (retryTimer) clearTimeout(retryTimer);
        handlers.onLiveChange(false);
        void connection.stop();
    };
}
