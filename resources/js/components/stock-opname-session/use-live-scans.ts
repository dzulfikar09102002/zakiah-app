import { router } from '@inertiajs/react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';
import { connectOpnameLive } from '@/lib/opname-live';
import type { OpnameLiveConfig, OpnameLiveEvent } from '@/lib/opname-live';
import productOpnameSessions from '@/routes/product-opname-sessions';
import type {
    LiveEmployee,
    LiveItem,
    LiveResponse,
    SessionStatus,
} from './types';

/** Tanpa realtime (belum dikonfigurasi): polling seperti semula. */
const POLL_MS = 2500;
/** Realtime dikonfigurasi tapi sedang putus: polling lebih jarang sampai tersambung lagi. */
const FALLBACK_MS = 5000;
/** Realtime tersambung: sinkron ulang sesekali untuk menutup event yang mungkin terlewat. */
const RESYNC_MS = 30_000;

type VersionedEmployee = LiveEmployee & { v: number };

/**
 * Daftar hasil scan yang selalu mengikuti server. Dengan realtime, perubahan dari petugas
 * lain datang lewat SignalR (sudah berisi angka terbaru) dan polling berhenti. Data dari
 * server dan dari event digabung berdasarkan nomor scan terbesar, jadi data lama tidak
 * pernah menimpa yang baru. Polling dan sinkron ulang berhenti saat aplikasi di latar belakang.
 */
export function useLiveScans(
    sessionId: number,
    status: SessionStatus,
    realtime: OpnameLiveConfig = null,
) {
    const [items, setItems] = useState<LiveItem[]>([]);
    const [employees, setEmployees] = useState<LiveEmployee[]>([]);
    const [loaded, setLoaded] = useState(false);
    const [live, setLive] = useState(false);
    const cursor = useRef(0);
    const busy = useRef(false);
    const again = useRef(false);
    // Produk dengan total 0 tetap disimpan (tidak ditampilkan) supaya nomor scannya
    // masih bisa dibandingkan bila event lama datang terlambat.
    const itemMap = useRef(new Map<number, LiveItem>());
    const employeeMap = useRef(new Map<number, VersionedEmployee>());

    const publishItems = useCallback(() => {
        setItems(
            Array.from(itemMap.current.values())
                .filter((item) => item.counted !== 0)
                .sort((a, b) => b.last_id - a.last_id),
        );
    }, []);

    const publishEmployees = useCallback(() => {
        setEmployees(
            Array.from(employeeMap.current.values())
                .filter((employee) => employee.qty > 0)
                .sort((a, b) => b.qty - a.qty)
                .map(({ employee_id, name, qty }) => ({
                    employee_id,
                    name,
                    qty,
                })),
        );
    }, []);

    const mergeItems = useCallback((incoming: LiveItem[]) => {
        let changed = false;

        incoming.forEach((item) => {
            const current = itemMap.current.get(item.product_id);

            if (!current || item.last_id >= current.last_id) {
                itemMap.current.set(item.product_id, item);
                changed = true;
            }
        });

        return changed;
    }, []);

    const refresh = useCallback(async () => {
        // Scan baru saat pengambilan masih jalan: ambil sekali lagi supaya langsung tampil.
        if (busy.current) {
            again.current = true;

            return;
        }

        busy.current = true;

        try {
            do {
                again.current = false;

                const response = await fetch(
                    productOpnameSessions.live(sessionId, {
                        query: { since: cursor.current },
                    }).url,
                    {
                        credentials: 'same-origin',
                        headers: {
                            Accept: 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                    },
                );

                // PJ membatalkan sesi: petugas lain dikembalikan ke daftar.
                if (response.status === 404) {
                    toast.error('Sesi SO ini sudah dibatalkan oleh PJ.');
                    router.visit(productOpnameSessions.index().url);

                    return;
                }

                if (!response.ok) {
                    return;
                }

                const body: LiveResponse = await response.json();
                const next = new Map<number, VersionedEmployee>(
                    body.employees.map((employee) => [
                        employee.employee_id,
                        { ...employee, v: body.cursor },
                    ]),
                );

                // Event yang lebih baru dari data ini tetap dipakai.
                employeeMap.current.forEach((employee, id) => {
                    if (employee.v > body.cursor) {
                        next.set(id, employee);
                    }
                });

                cursor.current = Math.max(cursor.current, body.cursor);
                employeeMap.current = next;
                publishEmployees();
                setLoaded(true);

                if (mergeItems(body.items)) {
                    publishItems();
                }

                // PJ menutup scan atau mengakhiri sesi: pindah ke tampilan yang sesuai.
                if (body.status !== status) {
                    router.reload();
                }
            } while (again.current);
        } catch {
            // Sinyal putus: dicoba lagi pada putaran berikutnya.
        } finally {
            busy.current = false;
        }
    }, [sessionId, status, mergeItems, publishItems, publishEmployees]);

    const applyEvent = useCallback(
        (event: OpnameLiveEvent) => {
            if (mergeItems(event.items)) {
                publishItems();
            }

            let employeesChanged = false;

            event.employees.forEach((employee) => {
                const current = employeeMap.current.get(employee.employee_id);

                if (!current || employee.v >= current.v) {
                    employeeMap.current.set(employee.employee_id, employee);
                    employeesChanged = true;
                }
            });

            if (employeesChanged) {
                publishEmployees();
            }

            if (event.status) {
                void refresh();
            }
        },
        [mergeItems, publishItems, publishEmployees, refresh],
    );

    const refreshRef = useRef(refresh);
    const applyRef = useRef(applyEvent);

    useEffect(() => {
        refreshRef.current = refresh;
        applyRef.current = applyEvent;
    }, [refresh, applyEvent]);

    const realtimeUrl = realtime?.url;
    const realtimeToken = realtime?.token;

    useEffect(() => {
        if (!realtimeUrl || !realtimeToken) {
            return;
        }

        return connectOpnameLive(
            { url: realtimeUrl, token: realtimeToken },
            {
                onEvent: (event) => applyRef.current(event),
                onConnected: () => void refreshRef.current(),
                onLiveChange: setLive,
            },
        );
    }, [realtimeUrl, realtimeToken]);

    const interval = !realtimeUrl ? POLL_MS : live ? RESYNC_MS : FALLBACK_MS;

    useEffect(() => {
        const timer = setInterval(() => {
            if (!document.hidden) {
                void refresh();
            }
        }, interval);

        const onVisible = () => {
            if (!document.hidden) {
                void refresh();
            }
        };

        document.addEventListener('visibilitychange', onVisible);
        void refresh();

        return () => {
            clearInterval(timer);
            document.removeEventListener('visibilitychange', onVisible);
        };
    }, [refresh, interval]);

    return { items, employees, loaded, refresh, live };
}
