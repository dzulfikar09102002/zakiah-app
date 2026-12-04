import { Form, Head, Link, router } from '@inertiajs/react';
import type {
    ColumnDef,
    OnChangeFn,
    VisibilityState,
} from '@tanstack/react-table';
import {
    createColumnHelper,
    getCoreRowModel,
    useReactTable,
} from '@tanstack/react-table';
import { parseISO } from 'date-fns';
import {
    ArrowDownToLine,
    ArrowLeft,
    ArrowUpDown,
    BadgePercent,
    Boxes,
    CalendarClock,
    FileSpreadsheet,
    Hourglass,
    Mail,
    MapPin,
    Phone,
    Search,
    ShoppingBag,
    Store,
    TrendingUp,
    Wallet,
} from 'lucide-react';
import { useMemo, useState } from 'react';
import ColumnVisibilityDropdown from '@/components/column-visibility-dropdown';
import DataTable from '@/components/data-table';
import DateRangePicker from '@/components/date-range-picker';
import { DeferredData } from '@/components/deferred-data';
import PrintPdfButton from '@/components/print-pdf-button';
import type {
    CardSummary,
    IncomingRow,
    Option,
    SalesByLocation,
    SalesRow,
    StockRow,
    SupplierIdentity,
} from '@/components/supplier-card/shared';
import {
    compactRupiah,
    currentQuery,
    KpiTile,
    LocationFilter,
    locationQuery,
    Monogram,
    number,
    percent,
    SellThroughRing,
    sellThroughTone,
} from '@/components/supplier-card/shared';
import TablePagination from '@/components/table-pagination';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Skeleton } from '@/components/ui/skeleton';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import AppLayout from '@/layouts/app-layout';
import type { Pagination } from '@/lib/model';
import { cn, formatDate, toRupiah } from '@/lib/utils';
import supplierCards from '@/routes/supplier-cards';
import type { BreadcrumbItem } from '@/types';

type Tab = 'stock' | 'sales' | 'incoming';

type Props = {
    supplier: SupplierIdentity;
    tab: Tab;
    locationOptions: Option[];
    locations: { id: number; name: string }[];
    start_at: string;
    end_at: string;
    summary?: CardSummary;
    salesByLocation?: SalesByLocation[];
    pagination?: Pagination<StockRow | SalesRow | IncomingRow>;
};

const stockSorts = [
    { value: 'value', label: 'Nilai stok terbesar' },
    { value: 'stock', label: 'Stok terbanyak' },
    { value: 'idle', label: 'Paling lama tidak laku' },
    { value: 'age', label: 'Stok paling lama' },
    { value: 'name', label: 'Nama A–Z' },
];

const right = (content: React.ReactNode, className?: string) => (
    <div className={cn('text-right tabular-nums', className)}>{content}</div>
);

const productCell = (name: string, sku: string, extra?: string | null) => (
    <div className="min-w-[180px]">
        <p className="leading-tight font-medium">{name}</p>
        <p className="mt-0.5 text-xs text-muted-foreground">
            {[sku, extra].filter(Boolean).join(' · ')}
        </p>
    </div>
);

/** Lencana "terakhir laku": belum pernah / > 90 hari / > 30 hari / baru. */
function IdleBadge({
    date,
    days,
}: {
    date: string | null;
    days: number | null;
}) {
    if (!date || days === null) {
        return (
            <Badge className="border-transparent bg-destructive/10 text-destructive">
                Belum pernah laku
            </Badge>
        );
    }

    const tone =
        days > 90
            ? 'bg-warning/15 text-warning'
            : days > 30
              ? 'bg-muted text-muted-foreground'
              : 'bg-success/12 text-success';

    return (
        <div className="flex flex-col items-start gap-0.5">
            <Badge className={cn('border-transparent', tone)}>
                {days === 0 ? 'Hari ini' : `${number(days)} hari lalu`}
            </Badge>
            <span className="text-[11px] text-muted-foreground">
                {formatDate(date)}
            </span>
        </div>
    );
}

function stockColumns(
    locations: { id: number; name: string }[],
): ColumnDef<StockRow>[] {
    const helper = createColumnHelper<StockRow>();

    return [
        helper.accessor('name', {
            header: 'Produk',
            cell: (info) =>
                productCell(
                    info.row.original.name,
                    info.row.original.sku,
                    [
                        info.row.original.category_name,
                        info.row.original.unit_name,
                    ]
                        .filter(Boolean)
                        .join(' · '),
                ),
        }),
        ...locations.map((location) =>
            helper.display({
                id: `loc_${location.id}`,
                header: () => right(location.name),
                meta: { label: location.name },
                cell: (info) => {
                    const qty = info.row.original.locations[location.id] ?? 0;

                    return right(
                        qty === 0 ? (
                            <span className="text-muted-foreground/50">–</span>
                        ) : (
                            number(qty)
                        ),
                        qty < 0 ? 'font-medium text-destructive' : undefined,
                    );
                },
            }),
        ),
        helper.accessor('total_stock', {
            header: () => right('Total'),
            meta: { label: 'Total' },
            cell: (info) =>
                right(
                    number(info.getValue()),
                    cn(
                        'font-semibold',
                        info.getValue() < 0 && 'text-destructive',
                    ),
                ),
        }),
        helper.accessor('hpp', {
            header: () => right('HPP'),
            meta: { label: 'HPP' },
            cell: (info) => right(toRupiah(info.getValue())),
        }),
        helper.accessor('stock_value', {
            header: () => right('Nilai Stok'),
            meta: { label: 'Nilai Stok' },
            cell: (info) =>
                right(toRupiah(info.getValue()), 'font-semibold text-primary'),
        }),
        helper.accessor('sell_price', {
            header: () => right('Harga Jual'),
            meta: { label: 'Harga Jual' },
            cell: (info) => right(toRupiah(info.getValue())),
        }),
        helper.accessor('sell_value', {
            header: () => right('Est. Nilai Jual'),
            meta: { label: 'Est. Nilai Jual' },
            cell: (info) => right(toRupiah(info.getValue())),
        }),
        helper.accessor('last_sold_at', {
            header: 'Terakhir Laku',
            meta: { label: 'Terakhir Laku' },
            cell: (info) => (
                <IdleBadge
                    date={info.row.original.last_sold_at}
                    days={info.row.original.idle_days}
                />
            ),
        }),
        helper.accessor('age_days', {
            header: () => right('Umur Stok'),
            meta: { label: 'Umur Stok' },
            cell: (info) =>
                info.getValue() === null
                    ? right('–')
                    : right(
                          <div className="flex flex-col items-end">
                              <span
                                  className={cn(
                                      'font-medium',
                                      (info.getValue() ?? 0) > 180 &&
                                          'text-warning',
                                  )}
                              >
                                  {number(info.getValue() ?? 0)} hari
                              </span>
                              <span className="text-[11px] text-muted-foreground">
                                  masuk{' '}
                                  {formatDate(info.row.original.last_in_at)}
                              </span>
                          </div>,
                      ),
        }),
    ] as ColumnDef<StockRow>[];
}

function salesColumns(): ColumnDef<SalesRow>[] {
    const helper = createColumnHelper<SalesRow>();

    return [
        helper.accessor('name', {
            header: 'Produk',
            cell: (info) =>
                productCell(
                    info.row.original.name,
                    info.row.original.sku,
                    info.row.original.category_name,
                ),
        }),
        helper.accessor('qty', {
            header: () => right('Terjual'),
            meta: { label: 'Terjual' },
            cell: (info) => right(number(info.getValue()), 'font-semibold'),
        }),
        helper.accessor('transactions', {
            header: () => right('Transaksi'),
            meta: { label: 'Transaksi' },
            cell: (info) => right(number(info.getValue())),
        }),
        helper.accessor('revenue', {
            header: () => right('Omzet'),
            meta: { label: 'Omzet' },
            cell: (info) =>
                right(toRupiah(info.getValue()), 'font-semibold text-primary'),
        }),
        helper.accessor('cogs', {
            header: () => right('HPP'),
            meta: { label: 'HPP' },
            cell: (info) => right(toRupiah(info.getValue())),
        }),
        helper.accessor('profit', {
            header: () => right('Laba Kotor'),
            meta: { label: 'Laba Kotor' },
            cell: (info) => {
                const revenue = info.row.original.revenue;
                const margin =
                    revenue > 0 ? (info.getValue() / revenue) * 100 : 0;

                return right(
                    <div className="flex flex-col items-end">
                        <span
                            className={cn(
                                'font-medium',
                                info.getValue() < 0
                                    ? 'text-destructive'
                                    : 'text-success',
                            )}
                        >
                            {toRupiah(info.getValue())}
                        </span>
                        <span className="text-[11px] text-muted-foreground">
                            margin {percent(margin)}
                        </span>
                    </div>,
                );
            },
        }),
        helper.accessor('last_sold_at', {
            header: () => right('Terakhir Laku'),
            meta: { label: 'Terakhir Laku' },
            cell: (info) => right(formatDate(info.getValue())),
        }),
    ] as ColumnDef<SalesRow>[];
}

function incomingColumns(): ColumnDef<IncomingRow>[] {
    const helper = createColumnHelper<IncomingRow>();

    return [
        helper.accessor('date', {
            header: 'Tanggal',
            cell: (info) => (
                <span className="whitespace-nowrap">
                    {formatDate(info.getValue(), true)}
                </span>
            ),
        }),
        helper.accessor('name', {
            header: 'Produk',
            cell: (info) =>
                productCell(info.row.original.name, info.row.original.sku),
        }),
        helper.accessor('location_name', {
            header: 'Toko',
            meta: { label: 'Toko' },
            cell: (info) => (
                <span className="inline-flex items-center gap-1.5">
                    <Store
                        className="size-3.5 text-muted-foreground"
                        aria-hidden
                    />
                    {info.getValue()}
                </span>
            ),
        }),
        helper.accessor('qty', {
            header: () => right('Qty'),
            meta: { label: 'Qty' },
            cell: (info) => right(number(info.getValue()), 'font-semibold'),
        }),
        helper.accessor('buying_price', {
            header: () => right('Harga Beli'),
            meta: { label: 'Harga Beli' },
            cell: (info) => right(toRupiah(info.getValue())),
        }),
        helper.accessor('value', {
            header: () => right('Nilai'),
            meta: { label: 'Nilai' },
            cell: (info) =>
                right(toRupiah(info.getValue()), 'font-semibold text-primary'),
        }),
    ] as ColumnDef<IncomingRow>[];
}

const defaultHidden: Record<Tab, VisibilityState> = {
    stock: { hpp: false, sell_price: false, sell_value: false },
    sales: { cogs: false },
    incoming: {},
};

const loadVisibility = (tab: Tab): VisibilityState => ({
    ...defaultHidden[tab],
    ...JSON.parse(localStorage.getItem(`supplierCardColumns:${tab}`) || '{}'),
});

/** Kolom tersembunyi disimpan terpisah per tab (localStorage). */
function useColumnVisibility(tab: Tab) {
    const [all, setAll] = useState<Record<Tab, VisibilityState>>(() => ({
        stock: loadVisibility('stock'),
        sales: loadVisibility('sales'),
        incoming: loadVisibility('incoming'),
    }));

    const setVisibility: OnChangeFn<VisibilityState> = (updater) =>
        setAll((prev) => {
            const next =
                typeof updater === 'function' ? updater(prev[tab]) : updater;
            localStorage.setItem(
                `supplierCardColumns:${tab}`,
                JSON.stringify(next),
            );

            return { ...prev, [tab]: next };
        });

    return [all[tab], setVisibility] as const;
}

function IdentityHero({
    supplier,
    summary,
}: {
    supplier: SupplierIdentity;
    summary?: CardSummary;
}) {
    const handleExport = () => {
        window.location.href = `${supplierCards.showExport(supplier.key).url}${window.location.search}`;
    };

    return (
        <section className="relative mb-6 overflow-hidden rounded-2xl border bg-card shadow-sm">
            {/* Pita atas bergradasi */}
            <div
                className={cn(
                    'relative h-28 overflow-hidden bg-gradient-to-br sm:h-32',
                    supplier.is_none
                        ? 'from-warning/80 via-warning/60 to-chart-2/50'
                        : 'from-primary via-primary/90 to-primary/70',
                )}
            >
                <div
                    aria-hidden
                    className="pointer-events-none absolute -top-20 right-10 size-64 rounded-full bg-gold/35 blur-3xl"
                />
                <div
                    aria-hidden
                    className="pointer-events-none absolute inset-0 [background-image:radial-gradient(white_1px,transparent_1px)] [background-size:16px_16px] opacity-[0.1]"
                />
            </div>

            <div className="relative px-5 pb-5 sm:px-7">
                <div className="-mt-12 flex flex-col gap-4 sm:-mt-14 lg:flex-row lg:items-end lg:justify-between">
                    <div className="flex flex-col gap-4 sm:flex-row sm:items-end">
                        <Monogram
                            name={supplier.name}
                            initial={supplier.initial}
                            seed={supplier.key}
                            isNone={supplier.is_none}
                            className="size-24 rounded-2xl bg-card text-2xl shadow-lg ring-4 ring-card sm:size-28 [&>svg]:size-10"
                        />
                        <div className="pb-1">
                            <div className="flex flex-wrap items-center gap-2">
                                <h1 className="text-2xl font-semibold tracking-tight sm:text-3xl">
                                    {supplier.name}
                                </h1>
                                {supplier.status && (
                                    <Badge
                                        className={cn(
                                            'border-transparent capitalize',
                                            supplier.status === 'active'
                                                ? 'bg-success/12 text-success'
                                                : 'bg-muted text-muted-foreground',
                                        )}
                                    >
                                        {supplier.status === 'active'
                                            ? 'Aktif'
                                            : 'Diarsipkan'}
                                    </Badge>
                                )}
                            </div>
                            <div className="mt-1.5 flex flex-wrap items-center gap-x-4 gap-y-1.5 text-sm text-muted-foreground">
                                {supplier.is_none ? (
                                    <span>
                                        Produk yang belum diberi supplier atau
                                        suppliernya sudah dihapus. Lengkapi di
                                        menu Produk.
                                    </span>
                                ) : (
                                    <>
                                        {supplier.code && (
                                            <span className="font-mono text-xs font-medium text-foreground">
                                                {supplier.code}
                                            </span>
                                        )}
                                        {supplier.phone && (
                                            <a
                                                href={`tel:${supplier.phone.replace(/\s+/g, '')}`}
                                                className="inline-flex items-center gap-1.5 hover:text-primary"
                                            >
                                                <Phone
                                                    className="size-3.5"
                                                    aria-hidden
                                                />
                                                {supplier.phone}
                                            </a>
                                        )}
                                        {supplier.email && (
                                            <a
                                                href={`mailto:${supplier.email}`}
                                                className="inline-flex items-center gap-1.5 hover:text-primary"
                                            >
                                                <Mail
                                                    className="size-3.5"
                                                    aria-hidden
                                                />
                                                {supplier.email}
                                            </a>
                                        )}
                                        {supplier.address && (
                                            <span className="inline-flex items-center gap-1.5">
                                                <MapPin
                                                    className="size-3.5"
                                                    aria-hidden
                                                />
                                                {supplier.address}
                                            </span>
                                        )}
                                        {!supplier.phone &&
                                            !supplier.email &&
                                            !supplier.address && (
                                                <span className="italic">
                                                    Kontak belum diisi
                                                </span>
                                            )}
                                    </>
                                )}
                            </div>
                        </div>
                    </div>

                    <div className="flex flex-wrap gap-2 pb-1">
                        <PrintPdfButton
                            url={supplierCards.showPdf(supplier.key).url}
                        />
                        <Button
                            type="button"
                            variant="outline"
                            onClick={handleExport}
                        >
                            <FileSpreadsheet /> Excel
                        </Button>
                    </div>
                </div>

                {summary && (
                    <div className="mt-5 flex flex-wrap gap-2 text-xs">
                        <span className="inline-flex items-center gap-1.5 rounded-full bg-muted px-3 py-1 text-muted-foreground">
                            <CalendarClock className="size-3.5" aria-hidden />
                            Terakhir laku:{' '}
                            <span className="font-medium text-foreground">
                                {summary.last_sold_at
                                    ? formatDate(summary.last_sold_at)
                                    : 'belum ada'}
                            </span>
                        </span>
                        <span className="inline-flex items-center gap-1.5 rounded-full bg-muted px-3 py-1 text-muted-foreground">
                            <Boxes className="size-3.5" aria-hidden />
                            <span className="font-medium text-foreground">
                                {number(summary.total_products)}
                            </span>{' '}
                            varian berstok
                        </span>
                    </div>
                )}
            </div>
        </section>
    );
}

function SummaryBento({
    summary,
    onIdleClick,
}: {
    summary: CardSummary;
    onIdleClick: () => void;
}) {
    const tone = sellThroughTone(summary.sell_through);

    return (
        <div className="mb-6 grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
            {/* Sell-through */}
            <div className="relative flex flex-col items-center justify-center gap-3 overflow-hidden rounded-xl border bg-card p-5 text-center shadow-xs sm:row-span-2">
                <div
                    aria-hidden
                    className="pointer-events-none absolute -top-16 left-1/2 size-48 -translate-x-1/2 rounded-full bg-primary/10 blur-3xl"
                />
                <SellThroughRing value={summary.sell_through} />
                <span
                    className={cn(
                        'rounded-full px-3 py-1 text-xs font-semibold',
                        tone.chip,
                    )}
                >
                    {tone.label}
                </span>
                <p className="text-xs text-muted-foreground">
                    {number(summary.sold_qty)} terjual dari{' '}
                    {number(
                        summary.sold_qty + Math.max(0, summary.total_stock),
                    )}{' '}
                    (terjual + sisa stok) · {summary.period_label}
                </p>
            </div>

            <KpiTile
                icon={Wallet}
                tone="primary"
                label="Nilai stok (HPP)"
                value={summary.stock_value}
                hint={`${number(summary.total_stock)} unit · ${number(summary.total_products)} varian`}
            />
            <KpiTile
                icon={BadgePercent}
                tone="gold"
                label="Est. nilai jual"
                value={summary.sell_value}
                hint={`Potensi margin ${compactRupiah(summary.sell_value - summary.stock_value)}`}
            />
            <KpiTile
                icon={ArrowDownToLine}
                label="Barang masuk"
                value={summary.incoming_qty}
                isCurrency={false}
                suffix="unit"
                hint={`Nilai ${toRupiah(summary.incoming_value)}`}
            />
            <KpiTile
                icon={ShoppingBag}
                label="Terjual"
                value={summary.sold_qty}
                isCurrency={false}
                suffix="unit"
                hint={`Omzet ${toRupiah(summary.revenue)} · ${number(summary.sold_products)} produk`}
            />
            <KpiTile
                icon={TrendingUp}
                tone="success"
                label="Laba kotor"
                value={summary.profit}
                hint={`Margin ${percent(summary.margin)} dari omzet`}
            />
            <button
                type="button"
                onClick={onIdleClick}
                className="cursor-pointer rounded-xl text-left focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
            >
                <KpiTile
                    icon={Hourglass}
                    tone={summary.idle_products > 0 ? 'warning' : 'success'}
                    label="Tidak laku > 90 hari"
                    value={summary.idle_products}
                    isCurrency={false}
                    suffix="varian"
                    className="h-full"
                    hint={
                        <span className="font-medium text-primary">
                            Lihat produknya →
                        </span>
                    }
                />
            </button>
        </div>
    );
}

function SalesByLocationCard({ data }: { data: SalesByLocation[] }) {
    const max = Math.max(1, ...data.map((row) => row.revenue));
    const total = data.reduce((sum, row) => sum + row.revenue, 0);

    return (
        <Card className="mb-6 gap-0 py-0">
            <CardContent className="p-5">
                <div className="mb-4 flex items-center justify-between gap-2">
                    <div>
                        <p className="font-semibold">Penjualan per toko</p>
                        <p className="text-sm text-muted-foreground">
                            Omzet produk supplier ini selama periode.
                        </p>
                    </div>
                    <span className="text-sm font-semibold tabular-nums">
                        {toRupiah(total)}
                    </span>
                </div>
                {data.length === 0 ? (
                    <p className="py-6 text-center text-sm text-muted-foreground">
                        Belum ada penjualan pada periode ini.
                    </p>
                ) : (
                    <ul className="space-y-3">
                        {data.map((row, index) => (
                            <li key={row.location_id}>
                                <div className="mb-1 flex items-baseline justify-between gap-2 text-sm">
                                    <span className="inline-flex items-center gap-2 font-medium">
                                        <Store
                                            className="size-3.5 text-muted-foreground"
                                            aria-hidden
                                        />
                                        {row.name}
                                    </span>
                                    <span className="text-muted-foreground tabular-nums">
                                        <span className="font-semibold text-foreground">
                                            {toRupiah(row.revenue)}
                                        </span>{' '}
                                        · {number(row.qty)} pcs
                                    </span>
                                </div>
                                <div className="h-2.5 overflow-hidden rounded-full bg-muted">
                                    <div
                                        className={cn(
                                            'h-full rounded-full motion-safe:transition-[width] motion-safe:duration-700',
                                            index === 0
                                                ? 'bg-gradient-to-r from-primary to-chart-4'
                                                : 'bg-primary/70',
                                        )}
                                        style={{
                                            width: `${(row.revenue / max) * 100}%`,
                                        }}
                                    />
                                </div>
                            </li>
                        ))}
                    </ul>
                )}
            </CardContent>
        </Card>
    );
}

function BentoSkeleton() {
    return (
        <div className="mb-6 grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <Skeleton className="h-[260px] rounded-xl sm:row-span-2 sm:h-auto" />
            {Array.from({ length: 6 }).map((_, i) => (
                <Skeleton key={i} className="h-[118px] rounded-xl" />
            ))}
        </div>
    );
}

export default function SupplierCardShow({
    supplier,
    tab,
    locationOptions,
    locations,
    start_at,
    end_at,
    summary,
    salesByLocation,
    pagination,
}: Props) {
    const params = currentQuery();
    const sort = String(params.sort ?? 'value');
    const url = supplierCards.show(supplier.key).url;

    const title = `Kartu Supplier · ${supplier.name}`;
    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Laporan', href: '#' },
        {
            title: 'Kartu Supplier',
            href: supplierCards.index({ query: locationQuery() }).url,
        },
        { title: supplier.name, href: url },
    ];

    const columns = useMemo(
        () =>
            (tab === 'sales'
                ? salesColumns()
                : tab === 'incoming'
                  ? incomingColumns()
                  : stockColumns(locations)) as ColumnDef<
                StockRow | SalesRow | IncomingRow
            >[],
        [tab, locations],
    );

    const [columnVisibility, setColumnVisibility] = useColumnVisibility(tab);
    const table = useReactTable({
        data: pagination?.data ?? [],
        columns,
        getCoreRowModel: getCoreRowModel(),
        onColumnVisibilityChange: setColumnVisibility,
        state: { columnVisibility },
    });

    const visit = (changes: Record<string, string | undefined>) => {
        const query: Record<string, unknown> = { ...params, ...changes };
        delete query.page;

        router.get(url, query as never, {
            preserveScroll: true,
            preserveState: true,
        });
    };

    const changeTab = (value: string) =>
        visit({ tab: value, sort: undefined, q: undefined });

    const handleSearch = (event: React.FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        const value = String(new FormData(event.currentTarget).get('q') ?? '');
        visit({ q: value || undefined });
    };

    const showIdle = () => {
        visit({ tab: 'stock', sort: 'idle', q: undefined });
        document
            .getElementById('supplier-card-tabs')
            ?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={title} />

            <Link
                href={supplierCards.index({ query: locationQuery() }).url}
                className="mb-3 inline-flex items-center gap-1.5 rounded-md text-sm font-medium text-muted-foreground transition-colors hover:text-primary focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
            >
                <ArrowLeft className="size-4" aria-hidden />
                Semua supplier
            </Link>

            <IdentityHero supplier={supplier} summary={summary} />

            {/* Filter: lokasi + periode penjualan & barang masuk */}
            <Form className="mb-6 flex flex-col gap-2 rounded-xl border bg-card p-3 shadow-xs lg:flex-row lg:items-center">
                <input type="hidden" name="tab" value={tab} />
                <LocationFilter options={locationOptions} />
                <div className="flex items-center gap-2">
                    <span className="hidden text-sm whitespace-nowrap text-muted-foreground xl:inline">
                        Periode jual & masuk
                    </span>
                    <DateRangePicker
                        key={`range-${start_at}-${end_at}`}
                        defaultStartDate={parseISO(start_at)}
                        defaultEndDate={parseISO(end_at)}
                    />
                </div>
                <Button type="submit" className="lg:ml-auto">
                    <Search /> Terapkan
                </Button>
            </Form>

            <DeferredData
                data="summary"
                value={summary}
                fallback={<BentoSkeleton />}
            >
                {(s) => <SummaryBento summary={s} onIdleClick={showIdle} />}
            </DeferredData>

            <DeferredData
                data="salesByLocation"
                value={salesByLocation}
                fallback={<Skeleton className="mb-6 h-40 rounded-xl" />}
            >
                {(data) => <SalesByLocationCard data={data} />}
            </DeferredData>

            <Card id="supplier-card-tabs" className="scroll-mt-20 gap-0 py-0">
                <div className="flex flex-col gap-3 border-b p-4 lg:flex-row lg:items-center lg:justify-between">
                    <Tabs value={tab} onValueChange={changeTab}>
                        <TabsList>
                            <TabsTrigger
                                value="stock"
                                className="cursor-pointer"
                            >
                                <Boxes /> Stok per toko
                            </TabsTrigger>
                            <TabsTrigger
                                value="sales"
                                className="cursor-pointer"
                            >
                                <ShoppingBag /> Penjualan
                            </TabsTrigger>
                            <TabsTrigger
                                value="incoming"
                                className="cursor-pointer"
                            >
                                <ArrowDownToLine /> Barang masuk
                            </TabsTrigger>
                        </TabsList>
                    </Tabs>

                    <div className="flex flex-wrap items-center gap-2">
                        <form
                            onSubmit={handleSearch}
                            role="search"
                            className="relative"
                        >
                            <Search
                                className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                                aria-hidden
                            />
                            <Input
                                key={`${tab}-${String(params.q ?? '')}`}
                                name="q"
                                defaultValue={String(params.q ?? '')}
                                placeholder="Cari produk / SKU..."
                                aria-label="Cari produk"
                                className="pl-9 sm:w-[220px]"
                            />
                        </form>
                        {tab === 'stock' && (
                            <Select
                                value={sort}
                                onValueChange={(value) =>
                                    visit({ sort: value })
                                }
                            >
                                <SelectTrigger
                                    className="w-[210px]"
                                    aria-label="Urutkan stok"
                                >
                                    <ArrowUpDown className="size-4 text-muted-foreground" />
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {stockSorts.map((option) => (
                                        <SelectItem
                                            key={option.value}
                                            value={option.value}
                                        >
                                            {option.label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        )}
                        <ColumnVisibilityDropdown table={table} />
                    </div>
                </div>

                <CardContent className="p-0 [&_td]:align-middle [&_td:first-child]:pl-4 [&_th:first-child]:pl-4">
                    <DataTable
                        loading={!pagination}
                        columns={columns}
                        table={table}
                        emptyMessage={
                            tab === 'stock'
                                ? 'Tidak ada stok untuk supplier ini di lokasi terpilih.'
                                : tab === 'sales'
                                  ? 'Belum ada penjualan pada periode ini.'
                                  : 'Belum ada barang masuk pada periode ini.'
                        }
                    />
                </CardContent>
                <div className="border-t px-4 py-3">
                    <TablePagination pagination={pagination} />
                </div>
            </Card>

            <p className="mt-4 text-xs text-muted-foreground">
                Stok = posisi saat ini. Nilai = qty × HPP produk saat ini; est.
                nilai jual = qty × harga jual saat ini. Penjualan & barang masuk
                mengikuti periode dan lokasi yang dipilih (jam WIB).
            </p>
        </AppLayout>
    );
}
