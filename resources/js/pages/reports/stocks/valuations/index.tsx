import { Form, Head, router } from '@inertiajs/react';
import type { VisibilityState } from '@tanstack/react-table';
import {
    createColumnHelper,
    getCoreRowModel,
    useReactTable,
    type ColumnDef,
} from '@tanstack/react-table';
import { endOfMonth, format, parseISO } from 'date-fns';
import {
    ArrowDownToLine,
    ArrowUpFromLine,
    FileSpreadsheet,
    Search,
    Wallet,
    WalletCards,
} from 'lucide-react';
import QueryString from 'qs';
import { useEffect, useMemo, useState } from 'react';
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
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import AppLayout from '@/layouts/app-layout';
import type { Pagination } from '@/lib/model';
import { cn, formatDate, toRupiah } from '@/lib/utils';
import reportStockValuation from '@/routes/report-stock-valuation';
import type { BreadcrumbItem } from '@/types';

type StockValuationData = {
    product_name: string;
    product_sku: string;
    category_name: string | null;
    product_unit_name: string;
    location_name: string | null;
    opening_qty: number;
    opening_hpp: number;
    opening_value: number;
    qty_in: number;
    qty_out: number;
    closing_qty: number;
    closing_hpp: number;
    closing_value: number;
};

type Summary = {
    period_label: string;
    total_rows: number;
    opening_qty: number;
    opening_value: number;
    qty_in: number;
    qty_out: number;
    closing_qty: number;
    closing_value: number;
};

type Option = {
    value: string | number;
    label: string;
};

type Mode = 'combined' | 'location';

type Props = {
    pagination?: Pagination<StockValuationData>;
    summary?: Summary;
    locationOptions: Option[];
    start_at: string;
    end_at: string;
    mode: Mode;
};

// Nilai "yyyy-MM" bila periode tepat satu bulan penuh, selain itu kosong.
const fullMonthOf = (startAt: string, endAt: string): string => {
    const start = parseISO(startAt);

    return start.getDate() === 1 &&
        format(endOfMonth(start), 'yyyy-MM-dd') === endAt
        ? format(start, 'yyyy-MM')
        : '';
};

const title = 'Laporan Nilai Stok';

const breadcrumbs: BreadcrumbItem[] = [
    {
        title,
        href: reportStockValuation.index().url,
    },
];

const number = (value: number) => Number(value).toLocaleString('id-ID');

// Angka minus (saldo dari data lama yang tidak cocok) diberi warna agar mudah dicek.
const qtyCell = (value: number) => (
    <span className={cn(value < 0 && 'font-medium text-destructive')}>
        {number(value)}
    </span>
);

const columnHelper = createColumnHelper<StockValuationData>();

const buildColumns = (mode: Mode) =>
    [
        columnHelper.accessor('product_name', { header: 'Produk' }),
        columnHelper.accessor('product_sku', { header: 'SKU' }),
        columnHelper.accessor('category_name', {
            header: 'Kategori',
            cell: (info) => info.getValue() ?? '-',
        }),
        ...(mode === 'location'
            ? [columnHelper.accessor('location_name', { header: 'Lokasi' })]
            : []),
        columnHelper.accessor('product_unit_name', { header: 'Satuan' }),
        columnHelper.accessor('opening_qty', {
            header: 'Saldo Awal',
            cell: (info) => qtyCell(info.getValue()),
        }),
        columnHelper.accessor('opening_hpp', {
            header: 'HPP Awal',
            cell: (info) => toRupiah(info.getValue()),
        }),
        columnHelper.accessor('opening_value', {
            header: 'Nilai Awal',
            cell: (info) => toRupiah(info.getValue()),
        }),
        columnHelper.accessor('qty_in', {
            header: 'Masuk',
            cell: (info) => number(info.getValue()),
        }),
        columnHelper.accessor('qty_out', {
            header: 'Keluar',
            cell: (info) => number(info.getValue()),
        }),
        columnHelper.accessor('closing_qty', {
            header: 'Saldo Akhir',
            cell: (info) => qtyCell(info.getValue()),
        }),
        columnHelper.accessor('closing_hpp', {
            header: 'HPP Akhir',
            cell: (info) => toRupiah(info.getValue()),
        }),
        columnHelper.accessor('closing_value', {
            header: 'Nilai Akhir',
            cell: (info) => toRupiah(info.getValue()),
        }),
    ] as ColumnDef<StockValuationData>[];

const defaultColumn: VisibilityState = {
    opening_hpp: false,
    closing_hpp: false,
};

const cachedColumnKey = 'stockValuationColumnVisibility';
const cachedColumn = JSON.parse(
    localStorage.getItem(cachedColumnKey) || JSON.stringify(defaultColumn),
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
    mode,
}: Props) => {
    const data = pagination?.data ?? [];
    const columns = useMemo(() => buildColumns(mode), [mode]);

    const [columnVisibility, setColumnVisibility] =
        useState<VisibilityState>(cachedColumn);
    const table = useReactTable({
        data,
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

    // Jalan pintas bulan: isi rentang tanggal 1 s/d akhir bulan, filter lain tetap.
    const handleMonthChange = (value: string) => {
        if (!value) return;

        const start = parseISO(`${value}-01`);
        const rest = { ...params };
        delete rest.month;
        delete rest.page;

        router.get(reportStockValuation.index().url, {
            ...rest,
            start_at: format(start, 'yyyy-MM-dd'),
            end_at: format(endOfMonth(start), 'yyyy-MM-dd'),
        });
    };

    const handleExport = () => {
        window.location.href = `${reportStockValuation.export().url}${window.location.search}`;
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={title} />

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
                            iconClassName="bg-blue-500/10 text-blue-600 dark:text-blue-400"
                            label="Nilai Saldo Awal"
                            value={toRupiah(
                                Number(summary?.opening_value ?? 0),
                            )}
                            valueClassName="text-blue-600 dark:text-blue-400"
                            description={`${number(summary?.opening_qty ?? 0)} unit · posisi ${formatDate(start_at)} 00:00`}
                        />
                        <SummaryCard
                            icon={ArrowDownToLine}
                            label="Barang Masuk"
                            value={number(summary?.qty_in ?? 0)}
                            description="Unit masuk selama periode"
                        />
                        <SummaryCard
                            icon={ArrowUpFromLine}
                            label="Barang Keluar"
                            value={number(summary?.qty_out ?? 0)}
                            description="Unit keluar selama periode"
                        />
                        <SummaryCard
                            icon={WalletCards}
                            iconClassName="bg-emerald-500/10 text-emerald-600 dark:text-emerald-400"
                            label="Nilai Saldo Akhir"
                            value={toRupiah(
                                Number(summary?.closing_value ?? 0),
                            )}
                            valueClassName="text-emerald-600 dark:text-emerald-400"
                            description={`${number(summary?.closing_qty ?? 0)} unit · posisi ${formatDate(end_at)} 23:59`}
                        />
                    </div>
                )}
            </DeferredData>

            <Card>
                <CardContent>
                    <Form className="mb-4 grid gap-2 lg:flex lg:justify-between">
                        <ColumnVisibilityDropdown table={table} />

                        <div className="grid gap-2 lg:flex">
                            <Input
                                name="search"
                                placeholder="Cari produk / SKU..."
                                defaultValue={String(params.search ?? '')}
                                className="lg:w-[200px]"
                            />

                            <Input
                                key={`month-${start_at}-${end_at}`}
                                type="month"
                                defaultValue={fullMonthOf(start_at, end_at)}
                                onChange={(e) =>
                                    handleMonthChange(e.target.value)
                                }
                                className="lg:w-[170px]"
                                aria-label="Pilih bulan"
                                title="Pilih bulan (otomatis isi tanggal 1 s/d akhir bulan)"
                            />

                            <DateRangePicker
                                key={`range-${start_at}-${end_at}`}
                                defaultStartDate={parseISO(start_at)}
                                defaultEndDate={parseISO(end_at)}
                            />

                            <Select name="mode" defaultValue={mode}>
                                <SelectTrigger className="lg:w-[190px]">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="combined">
                                        Gabungan semua toko
                                    </SelectItem>
                                    <SelectItem value="location">
                                        Per toko
                                    </SelectItem>
                                </SelectContent>
                            </Select>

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

                            <Button type="submit">
                                <Search /> Cari
                            </Button>
                            <PrintPdfButton
                                url={reportStockValuation.pdf().url}
                            />
                            <Button
                                type="button"
                                variant="outline"
                                onClick={handleExport}
                            >
                                <FileSpreadsheet /> Excel
                            </Button>
                        </div>
                    </Form>
                    <p className="mb-4 text-sm text-muted-foreground">
                        Nilai dihitung dengan HPP per tanggal (rata-rata harga
                        beli barang masuk s/d tanggal tersebut). Saldo awal =
                        posisi tanggal awal pukul 00:00 WIB, saldo akhir =
                        posisi tanggal akhir pukul 23:59 WIB (atau saat ini bila
                        tanggal akhir belum lewat). Pilih bulan untuk mengisi
                        tanggal 1 s/d akhir bulan secara otomatis.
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
