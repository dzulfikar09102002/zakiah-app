import { ArrowDownRight, ArrowUpRight } from 'lucide-react';
import { cn } from '@/lib/utils';

export type MismatchRow = {
    id: number;
    product_id: number;
    location_id: number;
    product_name: string;
    sku: string | null;
    location_name: string;
    stock: number;
    ledger: number;
    difference: number;
    value: number;
    updated_at: string | null;
};

export type LocationSummary = {
    location_id: number;
    location_name: string;
    items: number;
    over_items: number;
    under_items: number;
    over_qty: number;
    under_qty: number;
    value: number;
};

export type ReconciliationSummary = {
    items: number;
    over_items: number;
    under_items: number;
    over_qty: number;
    under_qty: number;
    value: number;
    locations: LocationSummary[];
    checked_locations: number;
    computed_at: string | null;
};

export const number = (value: number) =>
    Number(value ?? 0).toLocaleString('id-ID');

export const signed = (value: number) =>
    `${value > 0 ? '+' : value < 0 ? '−' : ''}${number(Math.abs(value))}`;

/**
 * Selisih stok sistem vs riwayat. Arah ditandai ikon + tanda +/− (bukan warna saja):
 * lebih = stok sistem melebihi riwayat, kurang = stok sistem di bawah riwayat.
 */
export function DifferenceChip({
    value,
    size = 'md',
}: {
    value: number;
    size?: 'sm' | 'md';
}) {
    const over = value > 0;
    const Icon = over ? ArrowUpRight : ArrowDownRight;

    return (
        <span
            className={cn(
                'inline-flex items-center gap-1 rounded-full font-semibold whitespace-nowrap tabular-nums ring-1 ring-inset',
                size === 'sm' ? 'px-2 py-0.5 text-xs' : 'px-2.5 py-1 text-sm',
                over
                    ? 'bg-success/10 text-success ring-success/25'
                    : 'bg-destructive/10 text-destructive ring-destructive/25',
            )}
            title={
                over
                    ? 'Stok sistem lebih banyak dari riwayat'
                    : 'Stok sistem lebih sedikit dari riwayat'
            }
        >
            <Icon className="size-3.5" aria-hidden />
            {signed(value)}
            <span className="sr-only">{over ? 'lebih' : 'kurang'}</span>
        </span>
    );
}

/**
 * Batang divergen per lokasi: kiri = kurang, kanan = lebih, panjang relatif terhadap
 * lokasi dengan selisih terbanyak.
 */
export function DivergingBar({
    under,
    over,
    max,
}: {
    under: number;
    over: number;
    max: number;
}) {
    const scale = (n: number) =>
        max > 0 ? Math.max((n / max) * 100, n > 0 ? 4 : 0) : 0;

    return (
        <div className="grid grid-cols-2 items-center gap-px" aria-hidden>
            <div className="flex h-2.5 justify-end overflow-hidden rounded-l-full bg-muted">
                <div
                    className="h-full rounded-l-full bg-destructive/70 transition-[width] duration-500 ease-out"
                    style={{ width: `${scale(under)}%` }}
                />
            </div>
            <div className="flex h-2.5 overflow-hidden rounded-r-full bg-muted">
                <div
                    className="h-full rounded-r-full bg-success/70 transition-[width] duration-500 ease-out"
                    style={{ width: `${scale(over)}%` }}
                />
            </div>
        </div>
    );
}

export async function fetchJson<T>(url: string): Promise<T> {
    const response = await fetch(url, {
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
        },
    });

    if (!response.ok) {
        throw new Error(String(response.status));
    }

    return response.json() as Promise<T>;
}
