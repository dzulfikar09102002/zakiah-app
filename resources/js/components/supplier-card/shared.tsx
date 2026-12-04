import type { LucideIcon } from 'lucide-react';
import { PackageX } from 'lucide-react';
import QueryString from 'qs';
import { useState } from 'react';
import LocationDropdown from '@/components/location-dropdown';
import { AnimatedValue } from '@/components/ui/count-up';
import { cn, toRupiah } from '@/lib/utils';

// -----------------------------------------------------------------------------
// Tipe data dari SupplierCardController / SupplierCardService
// -----------------------------------------------------------------------------

export type Option = { label: string; value: string | number };

export type SupplierListRow = {
    key: string;
    code: string | null;
    initial: string | null;
    name: string;
    status: string | null;
    city: string | null;
    is_none: boolean;
    total_products: number;
    total_stock: number;
    stock_value: number;
    sell_value: number;
    share: number;
};

export type SupplierListSummary = {
    total_suppliers: number;
    suppliers_with_stock: number;
    total_products: number;
    total_stock: number;
    stock_value: number;
    sell_value: number;
    coverage: number;
};

export type SupplierIdentity = {
    key: string;
    code: string | null;
    initial: string | null;
    name: string;
    phone: string | null;
    email: string | null;
    address: string | null;
    status: string | null;
    is_none: boolean;
};

export type CardSummary = {
    period_label: string;
    total_products: number;
    total_stock: number;
    stock_value: number;
    sell_value: number;
    sold_qty: number;
    sold_products: number;
    revenue: number;
    profit: number;
    margin: number;
    incoming_qty: number;
    incoming_value: number;
    sell_through: number;
    last_sold_at: string | null;
    idle_products: number;
};

export type StockRow = {
    product_id: number;
    sku: string;
    name: string;
    category_name: string | null;
    unit_name: string;
    locations: Record<string, number>;
    total_stock: number;
    hpp: number;
    stock_value: number;
    sell_price: number;
    sell_value: number;
    last_sold_at: string | null;
    idle_days: number | null;
    last_in_at: string | null;
    age_days: number | null;
};

export type SalesRow = {
    product_id: number;
    sku: string;
    name: string;
    category_name: string | null;
    qty: number;
    revenue: number;
    cogs: number;
    profit: number;
    transactions: number;
    last_sold_at: string | null;
};

export type IncomingRow = {
    id: number;
    date: string;
    sku: string;
    name: string;
    location_name: string;
    qty: number;
    buying_price: number;
    value: number;
};

export type SalesByLocation = {
    location_id: number;
    name: string;
    qty: number;
    revenue: number;
};

// -----------------------------------------------------------------------------
// Format angka
// -----------------------------------------------------------------------------

export const number = (value: number) =>
    Number(value ?? 0).toLocaleString('id-ID');

/** Rupiah ringkas untuk angka besar di kartu: Rp 1,48 M / Rp 36,8 jt. */
export const compactRupiah = (value: number): string => {
    const abs = Math.abs(value);
    const sign = value < 0 ? '-' : '';

    if (abs >= 1_000_000_000) {
        return `${sign}Rp ${(abs / 1_000_000_000).toLocaleString('id-ID', { maximumFractionDigits: 2 })} M`;
    }

    if (abs >= 1_000_000) {
        return `${sign}Rp ${(abs / 1_000_000).toLocaleString('id-ID', { maximumFractionDigits: 1 })} jt`;
    }

    return toRupiah(value);
};

export const percent = (value: number) =>
    `${Number(value ?? 0).toLocaleString('id-ID', { maximumFractionDigits: 1 })}%`;

// -----------------------------------------------------------------------------
// Monogram supplier: inisial berwarna tetap per supplier (warna chart tema).
// -----------------------------------------------------------------------------

const monogramTones = [
    'bg-chart-1/15 text-chart-1 ring-chart-1/25',
    'bg-chart-2/15 text-chart-2 ring-chart-2/25',
    'bg-chart-3/20 text-chart-5 ring-chart-3/30',
    'bg-chart-4/20 text-chart-1 ring-chart-4/30',
    'bg-chart-5/15 text-chart-5 ring-chart-5/25',
];

const hashKey = (key: string) =>
    [...key].reduce((hash, char) => (hash * 31 + char.charCodeAt(0)) >>> 0, 7);

export const monogramText = (name: string, initial?: string | null) => {
    if (initial && initial.trim()) {
        return initial.trim().slice(0, 3).toUpperCase();
    }

    const words = name.trim().split(/\s+/).filter(Boolean);

    return (
        words.length > 1
            ? `${words[0][0]}${words[1][0]}`
            : name.trim().slice(0, 2)
    ).toUpperCase();
};

export function Monogram({
    name,
    initial,
    seed,
    isNone = false,
    className,
}: {
    name: string;
    initial?: string | null;
    seed: string;
    isNone?: boolean;
    className?: string;
}) {
    if (isNone) {
        return (
            <div
                aria-hidden
                className={cn(
                    'flex size-10 shrink-0 items-center justify-center rounded-xl bg-warning/15 text-warning ring-1 ring-warning/30 ring-inset',
                    className,
                )}
            >
                <PackageX className="size-1/2" />
            </div>
        );
    }

    return (
        <div
            aria-hidden
            className={cn(
                'flex size-10 shrink-0 items-center justify-center rounded-xl text-xs font-bold tracking-wide ring-1 ring-inset',
                monogramTones[hashKey(seed) % monogramTones.length],
                className,
            )}
        >
            {monogramText(name, initial)}
        </div>
    );
}

// -----------------------------------------------------------------------------
// Ring sell-through (SVG): porsi terjual dari (terjual + sisa stok).
// -----------------------------------------------------------------------------

export const sellThroughTone = (value: number) => {
    if (value >= 60) {
        return {
            label: 'Laku keras',
            stroke: 'stroke-success',
            text: 'text-success',
            chip: 'bg-success/12 text-success',
        };
    }

    if (value >= 30) {
        return {
            label: 'Perputaran sedang',
            stroke: 'stroke-info',
            text: 'text-info',
            chip: 'bg-info/12 text-info',
        };
    }

    return {
        label: 'Perputaran lambat',
        stroke: 'stroke-warning',
        text: 'text-warning',
        chip: 'bg-warning/15 text-warning',
    };
};

export function SellThroughRing({
    value,
    size = 148,
}: {
    value: number;
    size?: number;
}) {
    const radius = 52;
    const circumference = 2 * Math.PI * radius;
    const clamped = Math.max(0, Math.min(100, value));
    const tone = sellThroughTone(clamped);

    return (
        <div
            className="relative"
            style={{ width: size, height: size }}
            role="img"
            aria-label={`Sell-through ${percent(clamped)}`}
        >
            <svg viewBox="0 0 120 120" className="size-full -rotate-90">
                <circle
                    cx="60"
                    cy="60"
                    r={radius}
                    fill="none"
                    strokeWidth="10"
                    className="stroke-primary/10"
                />
                <circle
                    cx="60"
                    cy="60"
                    r={radius}
                    fill="none"
                    strokeWidth="10"
                    strokeLinecap="round"
                    strokeDasharray={circumference}
                    strokeDashoffset={
                        circumference - (clamped / 100) * circumference
                    }
                    className={cn(
                        tone.stroke,
                        'motion-safe:transition-[stroke-dashoffset] motion-safe:duration-1000 motion-safe:ease-out',
                    )}
                />
            </svg>
            <div className="absolute inset-0 flex flex-col items-center justify-center">
                <span
                    className={cn(
                        'text-3xl font-bold tracking-tight tabular-nums',
                        tone.text,
                    )}
                >
                    {percent(clamped)}
                </span>
                <span className="text-[11px] font-medium tracking-wider text-muted-foreground uppercase">
                    Sell-through
                </span>
            </div>
        </div>
    );
}

// -----------------------------------------------------------------------------
// KPI tile
// -----------------------------------------------------------------------------

export function KpiTile({
    icon: Icon,
    label,
    value,
    isCurrency = true,
    compact = false,
    suffix,
    hint,
    tone = 'default',
    className,
}: {
    icon: LucideIcon;
    label: string;
    value: number;
    isCurrency?: boolean;
    compact?: boolean;
    suffix?: string;
    hint?: React.ReactNode;
    tone?: 'default' | 'primary' | 'gold' | 'success' | 'warning';
    className?: string;
}) {
    const tones = {
        default: 'bg-muted text-muted-foreground',
        primary: 'bg-primary/10 text-primary',
        gold: 'bg-gold/20 text-chart-5 dark:text-gold',
        success: 'bg-success/12 text-success',
        warning: 'bg-warning/15 text-warning',
    } as const;

    return (
        <div
            className={cn(
                'group relative overflow-hidden rounded-xl border bg-card p-4 shadow-xs transition-shadow duration-200 hover:shadow-md',
                className,
            )}
        >
            <div className="flex items-start justify-between gap-3">
                <p className="text-sm font-medium text-muted-foreground">
                    {label}
                </p>
                <span
                    className={cn(
                        'flex size-8 shrink-0 items-center justify-center rounded-lg',
                        tones[tone],
                    )}
                >
                    <Icon className="size-4" aria-hidden />
                </span>
            </div>
            <div
                className="mt-2 text-2xl font-bold tracking-tight tabular-nums"
                title={isCurrency ? toRupiah(value) : undefined}
            >
                {compact && isCurrency ? (
                    compactRupiah(value)
                ) : (
                    <AnimatedValue value={value} isCurrency={isCurrency} />
                )}
                {suffix && (
                    <span className="ml-1 text-sm font-medium text-muted-foreground">
                        {suffix}
                    </span>
                )}
            </div>
            {hint && (
                <div className="mt-1 text-xs text-muted-foreground">{hint}</div>
            )}
        </div>
    );
}

// -----------------------------------------------------------------------------
// Filter lokasi: state + hidden input (select_all_location / locs[] / exclude_locs[]).
// -----------------------------------------------------------------------------

const parseToNumberArray = (val: unknown): number[] => {
    if (!val) return [];

    if (Array.isArray(val)) {
        return val.map(Number);
    }

    return String(val).split(',').map(Number);
};

export const currentQuery = () =>
    QueryString.parse(window.location.search, { ignoreQueryPrefix: true });

/** Bagian query lokasi saja, untuk diteruskan ke link kartu supplier. */
export const locationQuery = (): Record<string, string | string[]> => {
    const query = currentQuery();
    const picked: Record<string, string | string[]> = {};

    for (const key of ['select_all_location', 'locs', 'exclude_locs']) {
        const value = query[key];

        if (typeof value === 'string') {
            picked[key] = value;
        } else if (Array.isArray(value)) {
            picked[key] = value.map(String);
        }
    }

    return picked;
};

export function LocationFilter({ options }: { options: Option[] }) {
    const params = currentQuery();
    const initialSelectAll = params.select_all_location !== '0';
    const initialLocs = parseToNumberArray(params.locs);
    const initialExcludeLocs = parseToNumberArray(params.exclude_locs);

    const [selectAll, setSelectAll] = useState<boolean>(initialSelectAll);
    const [locs, setLocs] = useState<number[]>(initialLocs);
    const [excludeLocs, setExcludeLocs] =
        useState<number[]>(initialExcludeLocs);

    return (
        <>
            <input
                type="hidden"
                name="select_all_location"
                value={selectAll ? '1' : '0'}
            />
            {locs.map((id, i) => (
                <input
                    key={`loc-${i}`}
                    type="hidden"
                    name="locs[]"
                    value={id}
                />
            ))}
            {excludeLocs.map((id, i) => (
                <input
                    key={`ex-loc-${i}`}
                    type="hidden"
                    name="exclude_locs[]"
                    value={id}
                />
            ))}
            <LocationDropdown
                multiSelect
                options={options.map((l) => ({
                    id: Number(l.value),
                    name: l.label,
                }))}
                defaultSelectAll={initialSelectAll}
                defaultIds={initialLocs}
                defaultExcludeIds={initialExcludeLocs}
                handleSelectAllChange={setSelectAll}
                handleIdsChange={setLocs}
                handleExcludeIdsChange={setExcludeLocs}
            />
        </>
    );
}
