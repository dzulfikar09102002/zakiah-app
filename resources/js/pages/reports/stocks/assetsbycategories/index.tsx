import { Form, Head, router } from '@inertiajs/react';
import type { VisibilityState } from '@tanstack/react-table';
import {
    createColumnHelper,
    getCoreRowModel,
    useReactTable,
    type ColumnDef,
} from '@tanstack/react-table';
import { parseISO } from 'date-fns';
import {
    ArrowLeftRight,
    Search,
    TrendingUp,
    Wallet,
    WalletCards,
} from 'lucide-react';
import QueryString from 'qs';
import { useEffect, useState } from 'react';

import ColumnVisibilityDropdown from '@/components/column-visibility-dropdown';
import DataTable from '@/components/data-table';
import DateRangePicker from '@/components/date-range-picker';
import { DeferredData, StatCardsSkeleton } from '@/components/deferred-data';
import LocationDropdown from '@/components/location-dropdown';
import PrintPdfButton from '@/components/print-pdf-button';
import TablePagination from '@/components/table-pagination';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/app-layout';
import type { Pagination } from '@/lib/model';
import { cn, formatDate, toRupiah } from '@/lib/utils';
import assetsByCategory from '@/routes/reports/assets-by-category';
import type { BreadcrumbItem } from '@/types';

export type CategoryAsset = {
    id: number | null;
    name: string;
    total_products: number;
    opening_qty: number;
    opening_value: number;
    qty_in: number;
    qty_out: number;
    closing_qty: number;
    closing_value: number;
    closing_sell_value: number;
};

export type AssetSummary = {
    period_label: string;
    total_categories: number;
    total_products: number;
    opening_qty: number;
    opening_value: number;
    qty_in: number;
    qty_out: number;
    closing_qty: number;
    closing_value: number;
    closing_sell_value: number;
};

type Option = {
    label: string;
    value: string | number;
};

type Props = {
    pagination?: Pagination<CategoryAsset>;
    summary?: AssetSummary;
    locationOptions: Option[];
    start_at: string;
    end_at: string;
};

const title = 'Nilai Aset per Kategori';

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Laporan',
        href: '#',
    },
    {
        title,
        href: assetsByCategory.index().url,
    },
];

const number = (value: number) => Number(value).toLocaleString('id-ID');

// Angka minus (saldo dari data lama yang tidak cocok) diberi warna agar mudah dicek.
const qtyCell = (value: number) => (
    <div
        className={cn(
            'text-right',
            value < 0 && 'font-medium text-destructive',
        )}
    >
        {number(value)}
    </div>
);

const right = (content: React.ReactNode, className?: string) => (
    <div className={cn('text-right', className)}>{content}</div>
);

const columnHelper = createColumnHelper<CategoryAsset>();

const columns = [
    columnHelper.accessor('name', {
        header: 'Kategori',
        cell: (info) => (
            <span className="font-semibold tracking-tight">
                {info.getValue()}
            </span>
        ),
    }),
    columnHelper.accessor('total_products', {
        header: () => right('Varian'),
        meta: { label: 'Varian' },
        cell: (info) => right(number(info.getValue())),
    }),
    columnHelper.accessor('opening_qty', {
        header: () => right('Saldo Awal'),
        meta: { label: 'Saldo Awal' },
        cell: (info) => qtyCell(info.getValue()),
    }),
    columnHelper.accessor('opening_value', {
        header: () => right('Nilai Awal'),
        meta: { label: 'Nilai Awal' },
        cell: (info) => right(toRupiah(info.getValue())),
    }),
    columnHelper.accessor('qty_in', {
        header: () => right('Masuk'),
        meta: { label: 'Masuk' },
        cell: (info) => right(number(info.getValue())),
    }),
    columnHelper.accessor('qty_out', {
        header: () => right('Keluar'),
        meta: { label: 'Keluar' },
        cell: (info) => right(number(info.getValue())),
    }),
    columnHelper.accessor('closing_qty', {
        header: () => right('Saldo Akhir'),
        meta: { label: 'Saldo Akhir' },
        cell: (info) => qtyCell(info.getValue()),
    }),
    columnHelper.accessor('closing_value', {
        header: () => right('Nilai Akhir'),
        meta: { label: 'Nilai Akhir' },
        cell: (info) =>
            right(
                toRupiah(info.getValue()),
                'font-semibold text-blue-600 dark:text-blue-400',
            ),
    }),
    columnHelper.accessor('closing_sell_value', {
        header: () => right('Est. Nilai Jual'),
        meta: { label: 'Est. Nilai Jual' },
        cell: (info) =>
            right(
                toRupiah(info.getValue()),
                'font-semibold text-emerald-600 dark:text-emerald-400',
            ),
    }),
] as ColumnDef<CategoryAsset>[];

const cachedColumnKey = 'assetsByCategoryColumnVisibility';
const cachedColumn: VisibilityState = JSON.parse(
    localStorage.getItem(cachedColumnKey) || '{}',
);

type SummaryCardProps = {
    icon: React.ElementType;
    iconClassName?: string;
    label: string;
    value: string;
    valueClassName?: string;
    description: string;
};

const SummaryCard = ({
    icon: Icon,
    iconClassName,
    label,
    value,
    valueClassName,
    description,
}: SummaryCardProps) => (
    <Card>
        <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-2">
            <CardTitle className="text-sm font-medium text-muted-foreground">
                {label}
            </CardTitle>
            <div
                className={cn(
                    'flex size-8 items-center justify-center rounded-md bg-muted',
                    iconClassName,
                )}
            >
                <Icon className="size-4" />
            </div>
        </CardHeader>
        <CardContent>
            <div className={cn('text-2xl font-bold', valueClassName)}>
                {value}
            </div>
            <CardDescription className="mt-1">{description}</CardDescription>
        </CardContent>
    </Card>
);

const parseToNumberArray = (val: unknown): number[] => {
    if (!val) return [];

    if (Array.isArray(val)) {
        return val.map(Number);
    }

    return String(val).split(',').map(Number);
};

export default ({
    pagination,
    summary,
    locationOptions,
    start_at,
    end_at,
}: Props) => {
    const [columnVisibility, setColumnVisibility] =
        useState<VisibilityState>(cachedColumn);
    const table = useReactTable({
        data: pagination?.data ?? [],
        columns,
        getCoreRowModel: getCoreRowModel(),
        onColumnVisibilityChange: setColumnVisibility,
        state: {
            columnVisibility,
        },
    });

    useEffect(() => {
        localStorage.setItem(cachedColumnKey, JSON.stringify(columnVisibility));
    }, [columnVisibility]);

    const params = QueryString.parse(window.location.search, {
        ignoreQueryPrefix: true,
    });

    const initialSelectAll = params.select_all_location !== '0';
    const initialLocs = parseToNumberArray(params.locs);
    const initialExcludeLocs = parseToNumberArray(params.exclude_locs);

    const [selectAllLocation, setSelectAllLocation] =
        useState<boolean>(initialSelectAll);
    const [locs, setLocs] = useState<number[]>(initialLocs);
    const [excludeLocs, setExcludeLocs] =
        useState<number[]>(initialExcludeLocs);

    const handleSearch = (event: React.FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        const value = String(
            new FormData(event.currentTarget).get('search') ?? '',
        );
        const query: Record<string, unknown> = {
            ...params,
            search: value || undefined,
        };
        delete query.page;

        router.get(assetsByCategory.index().url, query as never, {
            preserveScroll: true,
        });
    };

    const closingValue = Number(summary?.closing_value ?? 0);
    const sellValue = Number(summary?.closing_sell_value ?? 0);

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={title} />

            {/* Filter data: sama dengan Laporan Nilai Stok (lokasi, rentang tanggal, Cari). */}
            <Form className="mb-4">
                <input
                    type="hidden"
                    name="select_all_location"
                    value={selectAllLocation ? '1' : '0'}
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
                {params.search && (
                    <input
                        type="hidden"
                        name="search"
                        value={String(params.search)}
                    />
                )}

                <div className="flex w-full flex-col gap-3 lg:w-auto lg:flex-row lg:items-center lg:gap-2">
                    <div className="w-full lg:w-auto">
                        <LocationDropdown
                            multiSelect
                            options={locationOptions.map((l) => ({
                                id: Number(l.value),
                                name: l.label,
                            }))}
                            defaultSelectAll={initialSelectAll}
                            defaultIds={initialLocs}
                            defaultExcludeIds={initialExcludeLocs}
                            handleSelectAllChange={setSelectAllLocation}
                            handleIdsChange={setLocs}
                            handleExcludeIdsChange={setExcludeLocs}
                        />
                    </div>

                    <div className="w-full lg:w-auto">
                        <DateRangePicker
                            key={`range-${start_at}-${end_at}`}
                            defaultStartDate={parseISO(start_at)}
                            defaultEndDate={parseISO(end_at)}
                        />
                    </div>

                    <Button type="submit" className="w-full lg:w-auto">
                        <Search className="h-4 w-4" />
                        Cari
                    </Button>
                </div>
            </Form>

            {/* Ringkasan dihitung dari baris tabel yang sama (satu query). */}
            <DeferredData
                data="summary"
                value={summary}
                fallback={
                    <div className="mb-6">
                        <StatCardsSkeleton count={4} />
                    </div>
                }
            >
                {() => (
                    <div className="mb-6 grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        <SummaryCard
                            icon={Wallet}
                            iconClassName="bg-sky-500/10 text-sky-600 dark:text-sky-400"
                            label="Nilai Saldo Awal"
                            value={toRupiah(
                                Number(summary?.opening_value ?? 0),
                            )}
                            description={`${number(summary?.opening_qty ?? 0)} unit · posisi ${formatDate(start_at)} 00:00`}
                        />
                        <SummaryCard
                            icon={ArrowLeftRight}
                            label="Mutasi Barang"
                            value={`+${number(summary?.qty_in ?? 0)} / −${number(summary?.qty_out ?? 0)}`}
                            description={`${number(summary?.total_categories ?? 0)} kategori · ${number(summary?.total_products ?? 0)} varian produk`}
                        />
                        <SummaryCard
                            icon={WalletCards}
                            iconClassName="bg-blue-500/10 text-blue-600 dark:text-blue-400"
                            label="Nilai Saldo Akhir"
                            value={toRupiah(closingValue)}
                            valueClassName="text-blue-600 dark:text-blue-400"
                            description={`${number(summary?.closing_qty ?? 0)} unit · posisi ${formatDate(end_at)} 23:59`}
                        />
                        <SummaryCard
                            icon={TrendingUp}
                            iconClassName="bg-emerald-500/10 text-emerald-600 dark:text-emerald-400"
                            label="Est. Nilai Jual"
                            value={toRupiah(sellValue)}
                            valueClassName="text-emerald-600 dark:text-emerald-400"
                            description={`Potensi margin ${toRupiah(sellValue - closingValue)}`}
                        />
                    </div>
                )}
            </DeferredData>

            <Card>
                <CardContent>
                    {/* Tampilan tabel: cari kategori, kolom, cetak. */}
                    <div className="mb-4 flex flex-col gap-2 lg:flex-row lg:items-center lg:justify-between">
                        <form
                            onSubmit={handleSearch}
                            className="flex gap-2"
                            role="search"
                        >
                            <Input
                                key={String(params.search ?? '')}
                                name="search"
                                placeholder="Cari kategori..."
                                defaultValue={String(params.search ?? '')}
                                aria-label="Cari kategori"
                                className="sm:w-[220px]"
                            />
                            <Button
                                type="submit"
                                variant="outline"
                                size="icon"
                                aria-label="Cari kategori"
                            >
                                <Search className="h-4 w-4" />
                            </Button>
                        </form>

                        <div className="flex flex-wrap gap-2">
                            <ColumnVisibilityDropdown table={table} />
                            <PrintPdfButton url={assetsByCategory.pdf().url} />
                        </div>
                    </div>
                    <p className="mb-4 text-sm text-muted-foreground">
                        Qty saldo awal = posisi tanggal awal pukul 00:00 WIB,
                        saldo akhir = posisi tanggal akhir pukul 23:59 WIB (atau
                        saat ini bila belum lewat). Nilai = qty × HPP produk
                        saat ini; nilai jual = saldo akhir × harga jual saat
                        ini.
                    </p>
                    <DataTable
                        loading={!pagination}
                        columns={columns}
                        table={table}
                    />
                    <TablePagination pagination={pagination} />
                </CardContent>
            </Card>
        </AppLayout>
    );
};
