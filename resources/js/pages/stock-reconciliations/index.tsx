import { Form, Head, router } from '@inertiajs/react';
import {
    ArrowDownRight,
    ArrowUpDown,
    ArrowUpRight,
    ChevronRight,
    CircleCheckBig,
    ClipboardCheck,
    MapPin,
    RefreshCw,
    Scale,
    Search,
    ShieldCheck,
    Warehouse,
} from 'lucide-react';
import { useState } from 'react';
import { DeferredData } from '@/components/deferred-data';
import {
    DifferenceChip,
    DivergingBar,
    number,
} from '@/components/stock-reconciliation/shared';
import type {
    MismatchRow,
    ReconciliationSummary,
} from '@/components/stock-reconciliation/shared';
import TrailSheet from '@/components/stock-reconciliation/trail-sheet';
import {
    compactRupiah,
    currentQuery,
    LocationFilter,
} from '@/components/supplier-card/shared';
import TablePagination from '@/components/table-pagination';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import AppLayout from '@/layouts/app-layout';
import type { Pagination } from '@/lib/model';
import { cn, formatDate, toRupiah } from '@/lib/utils';
import stockReconciliations from '@/routes/stock-reconciliations';
import type { BreadcrumbItem } from '@/types';

type Props = {
    locationOptions: { label: string; value: number }[];
    includeWarehouse: boolean;
    sort: string;
    summary?: ReconciliationSummary;
    pagination?: Pagination<MismatchRow>;
};

const title = 'Rekonsiliasi Stok';

const breadcrumbs: BreadcrumbItem[] = [
    { title, href: stockReconciliations.index().url },
];

const sortOptions = [
    { value: 'difference', label: 'Selisih terbesar' },
    { value: 'updated', label: 'Terakhir berubah' },
    { value: 'name', label: 'Nama produk A–Z' },
];

const gridCols =
    'md:grid-cols-[minmax(0,2.6fr)_minmax(0,1.2fr)_minmax(0,0.8fr)_minmax(0,0.8fr)_minmax(0,1fr)_minmax(0,1.2fr)_1.25rem]';

/** Ganti satu/lebih parameter URL lalu muat ulang (halaman kembali ke 1). */
function visit(changes: Record<string, string | string[] | null>) {
    const query: Record<string, unknown> = { ...currentQuery() };
    delete query.page;

    for (const [key, value] of Object.entries(changes)) {
        if (value === null) {
            delete query[key];
        } else {
            query[key] = value;
        }
    }

    router.get(stockReconciliations.index().url, query as never, {
        preserveScroll: true,
        preserveState: true,
    });
}

export default function StockReconciliationIndex({
    locationOptions,
    includeWarehouse,
    sort,
    summary,
    pagination,
}: Props) {
    const params = currentQuery();
    const direction = String(params.direction ?? 'all');
    const [trailRow, setTrailRow] = useState<MismatchRow | null>(null);

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={title} />

            <Hero summary={summary} />

            <DeferredData data="summary" value={summary} fallback={null}>
                {(s) =>
                    s.locations.length > 0 ? (
                        <LocationBreakdown summary={s} />
                    ) : null
                }
            </DeferredData>

            <Card className="gap-0 overflow-hidden py-0">
                {/* Toolbar */}
                <div className="flex flex-col gap-3 border-b p-4">
                    <div className="flex flex-col gap-3 xl:flex-row xl:items-center xl:justify-between">
                        <Form className="flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center">
                            {(['sort', 'direction', 'gudang'] as const).map(
                                (key) =>
                                    params[key] ? (
                                        <input
                                            key={key}
                                            type="hidden"
                                            name={key}
                                            value={String(params[key])}
                                        />
                                    ) : null,
                            )}
                            <LocationFilter options={locationOptions} />
                            <div className="relative">
                                <Search
                                    className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                                    aria-hidden
                                />
                                <Input
                                    name="search"
                                    defaultValue={String(params.search ?? '')}
                                    placeholder="Cari nama / SKU / barcode…"
                                    aria-label="Cari produk"
                                    className="pl-9 sm:w-[240px]"
                                />
                            </div>
                            <Button type="submit">
                                <Search /> Cari
                            </Button>
                        </Form>

                        <Select
                            value={sort}
                            onValueChange={(value) =>
                                visit({
                                    sort: value === 'difference' ? null : value,
                                })
                            }
                        >
                            <SelectTrigger
                                className="w-full sm:w-[190px]"
                                aria-label="Urutkan"
                            >
                                <ArrowUpDown className="size-4 text-muted-foreground" />
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {sortOptions.map((option) => (
                                    <SelectItem
                                        key={option.value}
                                        value={option.value}
                                    >
                                        {option.label}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>

                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <ToggleGroup
                            type="single"
                            variant="outline"
                            size="sm"
                            value={direction}
                            onValueChange={(value) =>
                                value &&
                                visit({
                                    direction: value === 'all' ? null : value,
                                })
                            }
                            aria-label="Arah selisih"
                        >
                            <ToggleGroupItem value="all" className="px-3">
                                Semua
                            </ToggleGroupItem>
                            <ToggleGroupItem
                                value="over"
                                className="gap-1 px-3"
                            >
                                <ArrowUpRight
                                    className="size-3.5 text-success"
                                    aria-hidden
                                />
                                Stok lebih
                            </ToggleGroupItem>
                            <ToggleGroupItem
                                value="under"
                                className="gap-1 px-3"
                            >
                                <ArrowDownRight
                                    className="size-3.5 text-destructive"
                                    aria-hidden
                                />
                                Stok kurang
                            </ToggleGroupItem>
                        </ToggleGroup>

                        <div className="flex flex-wrap items-center gap-x-5 gap-y-2">
                            <RefreshInfo computedAt={summary?.computed_at} />
                            <div className="flex items-center gap-2">
                                <Switch
                                    id="include-warehouse"
                                    checked={includeWarehouse}
                                    onCheckedChange={(on) =>
                                        visit({
                                            gudang: on ? '1' : null,
                                            select_all_location: null,
                                            locs: null,
                                            exclude_locs: null,
                                        })
                                    }
                                />
                                <Label
                                    htmlFor="include-warehouse"
                                    className="flex cursor-pointer items-center gap-1.5 text-sm font-normal text-muted-foreground"
                                >
                                    <Warehouse className="size-4" aria-hidden />
                                    Tampilkan gudang
                                </Label>
                            </div>
                        </div>
                    </div>
                </div>

                {/* Header kolom (desktop) */}
                <div
                    className={cn(
                        'hidden items-center gap-x-4 border-b bg-muted/40 px-4 py-2.5 text-xs font-semibold tracking-wide text-muted-foreground uppercase md:grid',
                        gridCols,
                    )}
                >
                    <span>Produk</span>
                    <span>Lokasi</span>
                    <span className="text-right">Stok sistem</span>
                    <span className="text-right">Riwayat</span>
                    <span className="text-right">Selisih</span>
                    <span>Terakhir berubah</span>
                    <span className="sr-only">Jejak</span>
                </div>

                <DeferredData
                    data="pagination"
                    value={pagination}
                    fallback={<ListSkeleton />}
                >
                    {(page) =>
                        page.data.length ? (
                            <ul className="divide-y">
                                {page.data.map((row) => (
                                    <MismatchItem
                                        key={row.id}
                                        row={row}
                                        onOpen={() => setTrailRow(row)}
                                    />
                                ))}
                            </ul>
                        ) : (
                            <EmptyState
                                filtered={
                                    Boolean(params.search) ||
                                    direction !== 'all'
                                }
                            />
                        )
                    }
                </DeferredData>

                <div className="border-t px-4 py-3">
                    <TablePagination pagination={pagination} />
                </div>
            </Card>

            <TrailSheet
                row={trailRow}
                onOpenChange={(open) => !open && setTrailRow(null)}
            />
        </AppLayout>
    );
}

function Hero({ summary }: { summary?: ReconciliationSummary }) {
    const clean = summary !== undefined && summary.items === 0;

    return (
        <section
            className={cn(
                'relative mb-6 overflow-hidden rounded-2xl p-5 shadow-lg transition-colors duration-300 sm:p-7',
                clean
                    ? 'bg-success text-white'
                    : 'bg-primary text-primary-foreground',
            )}
        >
            <div
                aria-hidden
                className="pointer-events-none absolute inset-0 [background-image:radial-gradient(currentColor_1px,transparent_1px)] [mask-image:linear-gradient(to_left,black,transparent_70%)] [background-size:20px_20px] opacity-[0.07]"
            />
            <div
                aria-hidden
                className="pointer-events-none absolute -top-16 -right-16 size-56 rounded-full bg-white/10 blur-2xl"
            />

            <div className="relative">
                <div className="mb-5 flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
                    <div>
                        <p className="inline-flex items-center gap-2 rounded-full bg-white/10 px-3 py-1 text-xs font-medium tracking-wide ring-1 ring-white/15 ring-inset">
                            <ShieldCheck className="size-3.5" aria-hidden />
                            Monitoring Integritas Stok
                        </p>
                        <h1 className="mt-3 text-2xl font-semibold tracking-tight sm:text-3xl">
                            {title}
                        </h1>
                        <p className="mt-1 max-w-2xl text-sm opacity-80">
                            Barang yang angka stok sistemnya tidak sama dengan
                            jumlah riwayat keluar-masuknya. Buka jejaknya untuk
                            ditelusuri, lalu rekon manual lewat stock opname
                            atau penyesuaian stok.
                        </p>
                    </div>
                    {clean && (
                        <p className="inline-flex items-center gap-2 rounded-xl bg-white/15 px-4 py-2 text-sm font-semibold ring-1 ring-white/25 ring-inset">
                            <CircleCheckBig className="size-5" aria-hidden />
                            Semua stok cocok dengan riwayatnya
                        </p>
                    )}
                </div>

                <DeferredData
                    data="summary"
                    value={summary}
                    fallback={<HeroStatsSkeleton />}
                >
                    {(s) => (
                        <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                            <HeroStat
                                icon={Scale}
                                label="Barang selisih"
                                value={number(s.items)}
                                hint={`di ${number(s.locations.length)} dari ${number(s.checked_locations)} lokasi`}
                            />
                            <HeroStat
                                icon={ArrowUpRight}
                                label="Stok sistem lebih"
                                value={`+${number(s.over_qty)}`}
                                hint={`${number(s.over_items)} barang`}
                            />
                            <HeroStat
                                icon={ArrowDownRight}
                                label="Stok sistem kurang"
                                value={`−${number(s.under_qty)}`}
                                hint={`${number(s.under_items)} barang`}
                            />
                            <HeroStat
                                icon={ClipboardCheck}
                                label="Nilai selisih"
                                value={
                                    <span title={toRupiah(s.value)}>
                                        {compactRupiah(s.value)}
                                    </span>
                                }
                                hint="Qty selisih × harga beli terakhir"
                            />
                        </div>
                    )}
                </DeferredData>
            </div>
        </section>
    );
}

function HeroStat({
    label,
    value,
    hint,
    icon: Icon,
}: {
    label: string;
    value: React.ReactNode;
    hint?: React.ReactNode;
    icon: typeof Scale;
}) {
    return (
        <div className="rounded-xl bg-white/10 p-4 ring-1 ring-white/15 backdrop-blur-sm ring-inset">
            <p className="flex items-center gap-1.5 text-xs font-medium tracking-wide uppercase opacity-75">
                <Icon className="size-3.5" aria-hidden />
                {label}
            </p>
            <div className="mt-1 text-xl font-bold tracking-tight tabular-nums sm:text-2xl">
                {value}
            </div>
            {hint && <p className="mt-0.5 text-xs opacity-75">{hint}</p>}
        </div>
    );
}

function HeroStatsSkeleton() {
    return (
        <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
            {Array.from({ length: 4 }).map((_, i) => (
                <div
                    key={i}
                    className="h-[92px] rounded-xl bg-white/10 ring-1 ring-white/15 ring-inset motion-safe:animate-pulse"
                />
            ))}
        </div>
    );
}

function LocationBreakdown({ summary }: { summary: ReconciliationSummary }) {
    const max = Math.max(
        ...summary.locations.map((l) => Math.max(l.over_items, l.under_items)),
        1,
    );

    return (
        <Card className="mb-6 gap-0 py-0">
            <CardContent className="p-4 sm:p-5">
                <div className="mb-4 flex flex-wrap items-center justify-between gap-2">
                    <p className="flex items-center gap-2 font-semibold">
                        <MapPin className="size-4 text-primary" aria-hidden />
                        Sebaran per lokasi
                    </p>
                    <p className="flex items-center gap-4 text-xs text-muted-foreground">
                        <span className="flex items-center gap-1.5">
                            <span
                                className="size-2.5 rounded-full bg-destructive/70"
                                aria-hidden
                            />
                            Kurang
                        </span>
                        <span className="flex items-center gap-1.5">
                            <span
                                className="size-2.5 rounded-full bg-success/70"
                                aria-hidden
                            />
                            Lebih
                        </span>
                    </p>
                </div>
                <ul className="grid gap-x-8 gap-y-1 lg:grid-cols-2">
                    {summary.locations.map((l) => (
                        <li key={l.location_id}>
                            <button
                                type="button"
                                onClick={() =>
                                    visit({
                                        select_all_location: '0',
                                        locs: [String(l.location_id)],
                                        exclude_locs: null,
                                    })
                                }
                                className="grid w-full cursor-pointer grid-cols-[minmax(0,9rem)_minmax(0,1fr)_auto] items-center gap-3 rounded-lg px-2 py-2 text-left transition-colors duration-150 hover:bg-muted/60 focus-visible:bg-muted/60 focus-visible:outline-none"
                                title={`Tampilkan hanya ${l.location_name}`}
                            >
                                <span className="truncate text-sm font-medium">
                                    {l.location_name}
                                </span>
                                <DivergingBar
                                    under={l.under_items}
                                    over={l.over_items}
                                    max={max}
                                />
                                <span className="w-24 text-right text-xs text-muted-foreground tabular-nums">
                                    <span className="text-destructive">
                                        {number(l.under_items)}
                                    </span>
                                    {' · '}
                                    <span className="text-success">
                                        {number(l.over_items)}
                                    </span>
                                </span>
                            </button>
                        </li>
                    ))}
                </ul>
            </CardContent>
        </Card>
    );
}

function MismatchItem({
    row,
    onOpen,
}: {
    row: MismatchRow;
    onOpen: () => void;
}) {
    return (
        <li>
            <button
                type="button"
                onClick={onOpen}
                aria-label={`Lihat jejak ${row.product_name} di ${row.location_name}`}
                className={cn(
                    'group grid w-full cursor-pointer grid-cols-[minmax(0,1fr)_auto] items-center gap-x-4 gap-y-1 px-4 py-3 text-left transition-colors duration-150 hover:bg-muted/40 focus-visible:bg-muted/50 focus-visible:outline-none md:gap-y-0',
                    gridCols,
                )}
            >
                <span className="min-w-0">
                    <span className="block truncate leading-tight font-medium group-hover:underline">
                        {row.product_name}
                    </span>
                    <span className="mt-0.5 block truncate text-xs text-muted-foreground">
                        {row.sku || '-'}
                        <span className="md:hidden">
                            {' '}
                            · {row.location_name}
                        </span>
                    </span>
                </span>

                <span className="hidden truncate text-sm md:block">
                    {row.location_name}
                </span>
                <span className="hidden text-right text-sm font-semibold tabular-nums md:block">
                    {number(row.stock)}
                </span>
                <span className="hidden text-right text-sm text-muted-foreground tabular-nums md:block">
                    {number(row.ledger)}
                </span>

                <span className="justify-self-end">
                    <DifferenceChip value={row.difference} size="sm" />
                </span>

                <span className="col-span-2 text-xs text-muted-foreground md:col-span-1 md:text-sm">
                    <span className="md:hidden">
                        Stok {number(row.stock)} · Riwayat {number(row.ledger)}{' '}
                        ·{' '}
                    </span>
                    {formatDate(row.updated_at, true)}
                </span>

                <ChevronRight
                    className="hidden size-4 text-muted-foreground transition-transform duration-150 group-hover:translate-x-0.5 md:block"
                    aria-hidden
                />
            </button>
        </li>
    );
}

function RefreshInfo({ computedAt }: { computedAt?: string | null }) {
    const [refreshing, setRefreshing] = useState(false);

    if (!computedAt) {
        return null;
    }

    const refresh = () =>
        router.reload({
            only: ['summary', 'pagination'],
            headers: { 'X-Reconciliation-Refresh': '1' },
            onStart: () => setRefreshing(true),
            onFinish: () => setRefreshing(false),
        });

    return (
        <p className="flex items-center gap-1.5 text-xs text-muted-foreground">
            Dihitung {formatDate(computedAt, true).split(' ').pop()}
            <span aria-hidden>·</span>
            <button
                type="button"
                onClick={refresh}
                disabled={refreshing}
                className="inline-flex cursor-pointer items-center gap-1 rounded font-medium text-primary hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none disabled:cursor-wait disabled:opacity-60"
            >
                <RefreshCw
                    className={cn('size-3.5', refreshing && 'animate-spin')}
                    aria-hidden
                />
                {refreshing ? 'Menghitung…' : 'Hitung ulang'}
            </button>
        </p>
    );
}

function EmptyState({ filtered }: { filtered: boolean }) {
    return (
        <div className="flex flex-col items-center gap-2 px-4 py-16 text-center">
            <span className="flex size-14 items-center justify-center rounded-2xl bg-success/12 text-success">
                <CircleCheckBig className="size-7" aria-hidden />
            </span>
            <p className="mt-1 font-semibold">
                {filtered
                    ? 'Tidak ada selisih untuk filter ini'
                    : 'Semua stok cocok dengan riwayatnya'}
            </p>
            <p className="max-w-sm text-sm text-muted-foreground">
                {filtered
                    ? 'Coba ubah kata kunci, arah selisih, atau lokasi.'
                    : 'Selisih baru akan muncul di sini begitu ada perubahan stok tanpa riwayat.'}
            </p>
        </div>
    );
}

function ListSkeleton() {
    return (
        <div className="divide-y" role="status" aria-label="Memuat data">
            {Array.from({ length: 10 }).map((_, i) => (
                <div key={i} className="flex items-center gap-4 px-4 py-3.5">
                    <div className="flex-1 space-y-1.5">
                        <Skeleton className="h-4 w-2/5" />
                        <Skeleton className="h-3 w-1/4" />
                    </div>
                    <Skeleton className="h-6 w-16 rounded-full" />
                </div>
            ))}
        </div>
    );
}
