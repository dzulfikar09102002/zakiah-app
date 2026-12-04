import { Form, Head, Link, router } from '@inertiajs/react';
import {
    ArrowRight,
    ArrowUpDown,
    Boxes,
    ChevronRight,
    FileSpreadsheet,
    Layers,
    Search,
    ShieldAlert,
    Truck,
    Wallet,
} from 'lucide-react';
import { DeferredData } from '@/components/deferred-data';
import PrintPdfButton from '@/components/print-pdf-button';
import type {
    Option,
    SupplierListRow,
    SupplierListSummary,
} from '@/components/supplier-card/shared';
import {
    compactRupiah,
    currentQuery,
    LocationFilter,
    locationQuery,
    Monogram,
    number,
    percent,
} from '@/components/supplier-card/shared';
import TablePagination from '@/components/table-pagination';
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
import AppLayout from '@/layouts/app-layout';
import type { Pagination } from '@/lib/model';
import { cn, toRupiah } from '@/lib/utils';
import supplierCards from '@/routes/supplier-cards';
import type { BreadcrumbItem } from '@/types';

type Props = {
    pagination?: Pagination<SupplierListRow>;
    summary?: SupplierListSummary;
    locationOptions: Option[];
};

const title = 'Kartu Supplier';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Laporan', href: '#' },
    { title, href: supplierCards.index().url },
];

const sortOptions = [
    { value: 'value', label: 'Nilai stok terbesar' },
    { value: 'stock', label: 'Stok terbanyak' },
    { value: 'products', label: 'Varian terbanyak' },
    { value: 'name', label: 'Nama A–Z' },
];

const gridCols =
    'md:grid-cols-[minmax(0,2.4fr)_minmax(0,0.7fr)_minmax(0,0.8fr)_minmax(0,1.7fr)_minmax(0,1.1fr)_1.5rem]';

function HeroStat({
    label,
    value,
    hint,
}: {
    label: string;
    value: React.ReactNode;
    hint?: React.ReactNode;
}) {
    return (
        <div className="rounded-xl bg-white/10 p-4 ring-1 ring-white/15 backdrop-blur-sm ring-inset">
            <p className="text-xs font-medium tracking-wide text-primary-foreground/70 uppercase">
                {label}
            </p>
            <div className="mt-1 text-xl font-bold tracking-tight tabular-nums sm:text-2xl">
                {value}
            </div>
            {hint && (
                <p className="mt-0.5 text-xs text-primary-foreground/70">
                    {hint}
                </p>
            )}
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

function CoverageBar({ summary }: { summary: SupplierListSummary }) {
    const coverage = Math.max(0, Math.min(100, summary.coverage));
    const gap = 100 - coverage;

    return (
        <Card className="mb-6 gap-0 py-0">
            <CardContent className="flex flex-col gap-4 p-4 sm:p-5 lg:flex-row lg:items-center lg:gap-8">
                <div className="flex items-start gap-3 lg:w-[38%]">
                    <span
                        className={cn(
                            'flex size-9 shrink-0 items-center justify-center rounded-lg',
                            gap > 20
                                ? 'bg-warning/15 text-warning'
                                : 'bg-success/12 text-success',
                        )}
                    >
                        <ShieldAlert className="size-4" aria-hidden />
                    </span>
                    <div>
                        <p className="font-semibold">
                            Kelengkapan data supplier
                        </p>
                        <p className="text-sm text-muted-foreground">
                            {percent(coverage)} nilai stok sudah tercatat
                            suppliernya. Sisanya ada di kartu{' '}
                            <span className="font-medium text-foreground">
                                Tanpa Supplier
                            </span>
                            .
                        </p>
                    </div>
                </div>

                <div className="flex-1">
                    <div
                        className="flex h-3 w-full overflow-hidden rounded-full bg-muted"
                        role="progressbar"
                        aria-valuemin={0}
                        aria-valuemax={100}
                        aria-valuenow={coverage}
                        aria-label="Kelengkapan data supplier"
                    >
                        <div
                            className="h-full rounded-l-full bg-primary motion-safe:transition-[width] motion-safe:duration-700"
                            style={{ width: `${coverage}%` }}
                        />
                        <div
                            className="h-full bg-[repeating-linear-gradient(135deg,var(--color-warning)_0_6px,transparent_6px_10px)] opacity-60"
                            style={{ width: `${gap}%` }}
                        />
                    </div>
                    <div className="mt-2 flex justify-between text-xs text-muted-foreground">
                        <span className="inline-flex items-center gap-1.5">
                            <span className="size-2 rounded-full bg-primary" />
                            Tercatat {percent(coverage)}
                        </span>
                        <span className="inline-flex items-center gap-1.5">
                            <span className="size-2 rounded-full bg-warning" />
                            Tanpa supplier {percent(gap)}
                        </span>
                    </div>
                </div>

                <Button asChild variant="outline" className="shrink-0">
                    <Link
                        href={
                            supplierCards.show('none', {
                                query: locationQuery(),
                            }).url
                        }
                    >
                        Lihat produk tanpa supplier
                        <ArrowRight />
                    </Link>
                </Button>
            </CardContent>
        </Card>
    );
}

function SupplierRow({ row, rank }: { row: SupplierListRow; rank: number }) {
    const empty = row.total_stock === 0;

    return (
        <Link
            href={supplierCards.show(row.key, { query: locationQuery() }).url}
            prefetch
            className={cn(
                'group grid grid-cols-[auto_1fr_auto] items-center gap-x-3 gap-y-2 px-4 py-3.5 transition-colors duration-150 hover:bg-muted/60 focus-visible:bg-muted/60 focus-visible:outline-none md:gap-x-4',
                gridCols,
                row.is_none && 'bg-warning/[0.06] hover:bg-warning/10',
            )}
        >
            {/* Supplier */}
            <div className="col-span-2 flex min-w-0 items-center gap-3 md:col-span-1">
                <span className="hidden w-6 shrink-0 text-right text-xs font-medium text-muted-foreground tabular-nums sm:block">
                    {rank}
                </span>
                <Monogram
                    name={row.name}
                    initial={row.initial}
                    seed={row.key}
                    isNone={row.is_none}
                />
                <div className="min-w-0">
                    <p
                        className={cn(
                            'truncate font-semibold tracking-tight group-hover:text-primary',
                            empty && 'text-muted-foreground',
                        )}
                    >
                        {row.name}
                    </p>
                    <p className="truncate text-xs text-muted-foreground">
                        {row.is_none
                            ? 'Produk belum diberi supplier'
                            : [row.code, row.city]
                                  .filter(Boolean)
                                  .join(' · ') || '-'}
                    </p>
                </div>
            </div>

            <ChevronRight className="size-4 text-muted-foreground transition-transform duration-150 group-hover:translate-x-0.5 group-hover:text-primary md:order-last" />

            {/* Angka: mobile jadi baris kecil di bawah nama */}
            <div className="col-span-3 grid grid-cols-3 gap-2 text-sm md:contents">
                <div className="md:text-right">
                    <span className="text-xs text-muted-foreground md:hidden">
                        Varian{' '}
                    </span>
                    <span className="font-medium tabular-nums">
                        {number(row.total_products)}
                    </span>
                </div>
                <div className="md:text-right">
                    <span className="text-xs text-muted-foreground md:hidden">
                        Stok{' '}
                    </span>
                    <span
                        className={cn(
                            'font-medium tabular-nums',
                            row.total_stock < 0 && 'text-destructive',
                        )}
                    >
                        {number(row.total_stock)}
                    </span>
                </div>
                <div className="text-right md:hidden">
                    <span className="font-semibold tabular-nums">
                        {compactRupiah(row.stock_value)}
                    </span>
                </div>

                <div className="hidden md:block">
                    <div className="flex items-baseline justify-between gap-2">
                        <span
                            className="font-semibold tabular-nums"
                            title={toRupiah(row.stock_value)}
                        >
                            {toRupiah(row.stock_value)}
                        </span>
                        <span className="text-xs text-muted-foreground tabular-nums">
                            {percent(row.share)}
                        </span>
                    </div>
                    <div className="mt-1.5 h-1.5 overflow-hidden rounded-full bg-muted">
                        <div
                            className={cn(
                                'h-full rounded-full',
                                row.is_none ? 'bg-warning' : 'bg-primary',
                            )}
                            style={{
                                width: `${Math.max(row.share > 0 ? 2 : 0, Math.min(100, row.share))}%`,
                            }}
                        />
                    </div>
                </div>
                <div className="hidden text-right font-medium text-muted-foreground tabular-nums md:block">
                    {toRupiah(row.sell_value)}
                </div>
            </div>
        </Link>
    );
}

function ListSkeleton() {
    return (
        <div className="divide-y">
            {Array.from({ length: 8 }).map((_, i) => (
                <div key={i} className="flex items-center gap-3 px-4 py-3.5">
                    <Skeleton className="size-10 rounded-xl" />
                    <div className="flex-1 space-y-2">
                        <Skeleton className="h-4 w-1/3" />
                        <Skeleton className="h-3 w-1/5" />
                    </div>
                    <Skeleton className="hidden h-4 w-40 md:block" />
                </div>
            ))}
        </div>
    );
}

export default function SupplierCardIndex({
    pagination,
    summary,
    locationOptions,
}: Props) {
    const params = currentQuery();
    const sort = String(params.sort ?? 'value');
    const startRank =
        ((pagination?.current_page ?? 1) - 1) * (pagination?.per_page ?? 10);

    const changeSort = (value: string) => {
        const query: Record<string, unknown> = { ...params, sort: value };
        delete query.page;

        router.get(supplierCards.index().url, query as never, {
            preserveScroll: true,
            preserveState: true,
        });
    };

    const handleExport = () => {
        window.location.href = `${supplierCards.export().url}${window.location.search}`;
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={title} />

            {/* Hero */}
            <section className="relative mb-6 overflow-hidden rounded-2xl bg-gradient-to-br from-primary via-primary to-primary/80 p-5 text-primary-foreground shadow-lg sm:p-7">
                <div
                    aria-hidden
                    className="pointer-events-none absolute -top-24 -right-16 size-72 rounded-full bg-gold/30 blur-3xl"
                />
                <div
                    aria-hidden
                    className="pointer-events-none absolute -bottom-28 left-1/3 size-72 rounded-full bg-chart-4/25 blur-3xl"
                />
                <div
                    aria-hidden
                    className="pointer-events-none absolute inset-0 [background-image:radial-gradient(currentColor_1px,transparent_1px)] [background-size:18px_18px] opacity-[0.08]"
                />

                <div className="relative">
                    <div className="mb-5 flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
                        <div>
                            <p className="inline-flex items-center gap-2 rounded-full bg-white/10 px-3 py-1 text-xs font-medium tracking-wide ring-1 ring-white/15 ring-inset">
                                <Truck className="size-3.5" aria-hidden />
                                Laporan Stok
                            </p>
                            <h1 className="mt-3 text-2xl font-semibold tracking-tight sm:text-3xl">
                                Kartu Supplier
                            </h1>
                            <p className="mt-1 max-w-xl text-sm text-primary-foreground/75">
                                Stok saat ini per supplier. Buka kartu untuk
                                melihat stok per toko, penjualan, dan barang
                                masuk dari supplier tersebut.
                            </p>
                        </div>
                    </div>

                    <DeferredData
                        data="summary"
                        value={summary}
                        fallback={<HeroStatsSkeleton />}
                    >
                        {(s) => (
                            <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                                <HeroStat
                                    label="Supplier berstok"
                                    value={number(s.suppliers_with_stock)}
                                    hint={`dari ${number(s.total_suppliers)} supplier terdaftar`}
                                />
                                <HeroStat
                                    label="Total stok"
                                    value={`${number(s.total_stock)}`}
                                    hint={`${number(s.total_products)} varian produk`}
                                />
                                <HeroStat
                                    label="Nilai stok (HPP)"
                                    value={
                                        <span title={toRupiah(s.stock_value)}>
                                            {compactRupiah(s.stock_value)}
                                        </span>
                                    }
                                    hint="Qty × HPP produk saat ini"
                                />
                                <HeroStat
                                    label="Est. nilai jual"
                                    value={
                                        <span title={toRupiah(s.sell_value)}>
                                            {compactRupiah(s.sell_value)}
                                        </span>
                                    }
                                    hint={`Potensi margin ${compactRupiah(s.sell_value - s.stock_value)}`}
                                />
                            </div>
                        )}
                    </DeferredData>
                </div>
            </section>

            <DeferredData data="summary" value={summary} fallback={null}>
                {(s) => <CoverageBar summary={s} />}
            </DeferredData>

            <Card className="gap-0 overflow-hidden py-0">
                {/* Toolbar */}
                <div className="flex flex-col gap-3 border-b p-4 lg:flex-row lg:items-center lg:justify-between">
                    <Form className="flex flex-col gap-2 sm:flex-row sm:items-center">
                        {params.sort && (
                            <input
                                type="hidden"
                                name="sort"
                                value={String(params.sort)}
                            />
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
                                placeholder="Cari nama / kode supplier..."
                                aria-label="Cari supplier"
                                className="pl-9 sm:w-[240px]"
                            />
                        </div>
                        <Button type="submit">
                            <Search /> Cari
                        </Button>
                    </Form>

                    <div className="flex flex-wrap items-center gap-2">
                        <Select value={sort} onValueChange={changeSort}>
                            <SelectTrigger
                                className="w-[190px]"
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
                        <PrintPdfButton url={supplierCards.pdf().url} />
                        <Button
                            type="button"
                            variant="outline"
                            onClick={handleExport}
                        >
                            <FileSpreadsheet /> Excel
                        </Button>
                    </div>
                </div>

                {/* Header kolom (desktop) */}
                <div
                    className={cn(
                        'hidden gap-x-4 border-b bg-muted/40 px-4 py-2.5 text-xs font-semibold tracking-wide text-muted-foreground uppercase md:grid',
                        gridCols,
                    )}
                >
                    <span className="flex items-center gap-2 pl-9">
                        <Layers className="size-3.5" aria-hidden />
                        Supplier
                    </span>
                    <span className="text-right">Varian</span>
                    <span className="flex items-center justify-end gap-1.5">
                        <Boxes className="size-3.5" aria-hidden />
                        Stok
                    </span>
                    <span className="flex items-center gap-1.5">
                        <Wallet className="size-3.5" aria-hidden />
                        Nilai stok & porsi
                    </span>
                    <span className="text-right">Est. nilai jual</span>
                    <span />
                </div>

                <DeferredData value={pagination} fallback={<ListSkeleton />}>
                    {(page) =>
                        page.data.length ? (
                            <div className="divide-y">
                                {page.data.map((row, i) => (
                                    <SupplierRow
                                        key={row.key}
                                        row={row}
                                        rank={startRank + i + 1}
                                    />
                                ))}
                            </div>
                        ) : (
                            <div className="flex flex-col items-center gap-2 px-4 py-16 text-center">
                                <Truck
                                    className="size-10 text-muted-foreground/60"
                                    aria-hidden
                                />
                                <p className="font-medium">
                                    Supplier tidak ditemukan
                                </p>
                                <p className="text-sm text-muted-foreground">
                                    Coba kata kunci atau lokasi lain.
                                </p>
                            </div>
                        )
                    }
                </DeferredData>

                <div className="border-t px-4 py-3">
                    <TablePagination pagination={pagination} />
                </div>
            </Card>
        </AppLayout>
    );
}
