import { History, Info, PackageSearch } from 'lucide-react';
import { useEffect, useState } from 'react';
import { toast } from 'sonner';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { cn, formatDate } from '@/lib/utils';
import stockReconciliations from '@/routes/stock-reconciliations';
import { DifferenceChip, fetchJson, number, signed } from './shared';
import type { MismatchRow } from './shared';

type Trail = {
    stock: number;
    ledger: number;
    total_movements: number;
    movements: {
        id: number;
        type: string;
        stock_in: number;
        stock_out: number;
        balance: number;
        created_at: string | null;
    }[];
};

/**
 * Jejak satu baris stok: riwayat pergerakan terbaru dengan saldo berjalan menurut riwayat.
 * Dipakai untuk menelusuri selisih sebelum direkon manual.
 */
export default function TrailSheet({
    row,
    onOpenChange,
}: {
    row: MismatchRow | null;
    onOpenChange: (open: boolean) => void;
}) {
    const [loaded, setLoaded] = useState<{ id: number; data: Trail } | null>(
        null,
    );
    const trail = row && loaded?.id === row.id ? loaded.data : null;

    useEffect(() => {
        if (!row) {
            return;
        }

        let cancelled = false;
        const id = row.id;

        fetchJson<Trail>(stockReconciliations.logs(id).url)
            .then((data) => !cancelled && setLoaded({ id, data }))
            .catch(() => {
                if (!cancelled) {
                    toast.error('Jejak stok gagal dimuat, coba lagi.');
                }
            });

        return () => {
            cancelled = true;
        };
    }, [row]);

    // Angka terbaru dari server (bisa berubah sejak daftar dihitung).
    const stock = trail?.stock ?? row?.stock ?? 0;
    const ledger = trail?.ledger ?? row?.ledger ?? 0;
    const difference = stock - ledger;

    return (
        <Sheet open={row !== null} onOpenChange={onOpenChange}>
            <SheetContent className="w-full gap-0 overflow-y-auto p-0 sm:max-w-lg">
                <SheetHeader className="border-b bg-muted/30 p-5">
                    <SheetTitle className="pr-6 leading-snug">
                        {row?.product_name}
                    </SheetTitle>
                    <SheetDescription>
                        {[row?.sku, row?.location_name]
                            .filter(Boolean)
                            .join(' · ')}
                    </SheetDescription>

                    {row && (
                        <dl className="mt-3 grid grid-cols-3 gap-2 text-center">
                            <Stat label="Stok sistem" value={number(stock)} />
                            <Stat label="Riwayat" value={number(ledger)} />
                            <div className="flex flex-col items-center justify-center rounded-lg border bg-card p-2.5">
                                <dt className="text-[11px] font-medium tracking-wide text-muted-foreground uppercase">
                                    Selisih
                                </dt>
                                <dd className="mt-1">
                                    {difference === 0 ? (
                                        <span className="text-sm font-semibold text-success">
                                            Cocok
                                        </span>
                                    ) : (
                                        <DifferenceChip
                                            value={difference}
                                            size="sm"
                                        />
                                    )}
                                </dd>
                            </div>
                        </dl>
                    )}
                </SheetHeader>

                <div className="space-y-4 p-5">
                    <p className="flex gap-2 rounded-lg bg-muted/60 p-3 text-sm text-muted-foreground">
                        <Info className="mt-0.5 size-4 shrink-0" aria-hidden />
                        <span>
                            Saldo dihitung dari riwayat. Selisih berarti angka
                            stok pernah diubah tanpa pergerakan tercatat. Rekon
                            manual lewat stock opname atau penyesuaian stok.
                        </span>
                    </p>

                    <section aria-labelledby="trail-movements">
                        <h3
                            id="trail-movements"
                            className="mb-3 flex items-center justify-between gap-2 text-sm font-semibold"
                        >
                            <span className="flex items-center gap-2">
                                <History
                                    className="size-4 text-primary"
                                    aria-hidden
                                />
                                Riwayat pergerakan terakhir
                            </span>
                            {trail && trail.total_movements > 0 && (
                                <span className="text-xs font-normal text-muted-foreground">
                                    {number(trail.movements.length)} dari{' '}
                                    {number(trail.total_movements)}
                                </span>
                            )}
                        </h3>

                        {!trail ? (
                            <div
                                className="space-y-2"
                                role="status"
                                aria-label="Memuat"
                            >
                                {Array.from({ length: 6 }).map((_, i) => (
                                    <Skeleton key={i} className="h-11 w-full" />
                                ))}
                            </div>
                        ) : trail.movements.length === 0 ? (
                            <div className="flex flex-col items-center gap-2 rounded-lg border border-dashed py-8 text-center text-sm text-muted-foreground">
                                <PackageSearch className="size-6" aria-hidden />
                                Belum ada riwayat pergerakan.
                            </div>
                        ) : (
                            <div className="overflow-hidden rounded-lg border">
                                <div className="grid grid-cols-[minmax(0,1fr)_4.5rem_4.5rem] gap-2 border-b bg-muted/40 px-3 py-2 text-[11px] font-semibold tracking-wide text-muted-foreground uppercase">
                                    <span>Jenis</span>
                                    <span className="text-right">Qty</span>
                                    <span className="text-right">Saldo</span>
                                </div>
                                <ul className="divide-y">
                                    {trail.movements.map((movement) => {
                                        const delta =
                                            movement.stock_in -
                                            movement.stock_out;

                                        return (
                                            <li
                                                key={movement.id}
                                                className="grid grid-cols-[minmax(0,1fr)_4.5rem_4.5rem] items-center gap-2 px-3 py-2.5"
                                            >
                                                <div className="min-w-0">
                                                    <p className="truncate text-sm font-medium">
                                                        {movement.type}
                                                    </p>
                                                    <p className="text-xs text-muted-foreground">
                                                        {formatDate(
                                                            movement.created_at,
                                                            true,
                                                        )}
                                                    </p>
                                                </div>
                                                <span
                                                    className={cn(
                                                        'text-right text-sm font-semibold tabular-nums',
                                                        delta > 0
                                                            ? 'text-success'
                                                            : delta < 0
                                                              ? 'text-destructive'
                                                              : 'text-muted-foreground',
                                                    )}
                                                >
                                                    {delta === 0
                                                        ? '0'
                                                        : signed(delta)}
                                                </span>
                                                <span className="text-right text-sm text-muted-foreground tabular-nums">
                                                    {number(movement.balance)}
                                                </span>
                                            </li>
                                        );
                                    })}
                                </ul>
                            </div>
                        )}
                    </section>
                </div>
            </SheetContent>
        </Sheet>
    );
}

function Stat({ label, value }: { label: string; value: string }) {
    return (
        <div className="rounded-lg border bg-card p-2.5">
            <dt className="text-[11px] font-medium tracking-wide text-muted-foreground uppercase">
                {label}
            </dt>
            <dd className="mt-0.5 text-lg font-bold tabular-nums">{value}</dd>
        </div>
    );
}
