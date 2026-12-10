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
    ChevronRight,
    FileSpreadsheet,
    Search,
    TrendingUp,
    Wallet,
    WalletCards,
} from 'lucide-react';
import QueryString from 'qs';
import { useCallback, useEffect, useRef, useState } from 'react';
import ColumnVisibilityDropdown from '@/components/column-visibility-dropdown';
import DataTable from '@/components/data-table';
import DateRangePicker from '@/components/date-range-picker';
import { DeferredData, StatCardsSkeleton } from '@/components/deferred-data';
import LocationDropdown from '@/components/location-dropdown';
import PrintPdfButton from '@/components/print-pdf-button';
import BalanceDetailDialog, {
    type BalanceDetailRow,
    type BalanceKind,
} from '@/components/stock-valuation/balance-detail-dialog';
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
import reportStockValuation from '@/routes/report-stock-valuation';
import type { BreadcrumbItem } from '@/types';

type StockValuationData = {
    product_name: string;
    product_sku: string;
    category_name: string | null;
    product_unit_name: string;
    hpp: number;
    opening_qty: number;
    opening_value: number;
    qty_in: number;
    qty_out: number;
    closing_qty: number;
    closing_value: number;
    sell_price: number;
    closing_sell_value: number;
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
    closing_sell_value: number;
};

type Option = {
    value: string | number;
    label: string;
};

type Props = {
    pagination?: Pagination<StockValuationData>;
    summary?: Summary;
    locationOptions: Option[];
    start_at: string;
    end_at: string;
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

const columns = [
    columnHelper.accessor('product_name', { header: 'Produk' }),
    columnHelper.accessor('product_sku', { header: 'SKU' }),
    columnHelper.accessor('category_name', {
        header: 'Kategori',
        cell: (info) => info.getValue() ?? '-',
    }),
    columnHelper.accessor('product_unit_name', { header: 'Satuan' }),
    columnHelper.accessor('hpp', {
        header: 'HPP',
        cell: (info) => toRupiah(info.getValue()),
    }),
    columnHelper.accessor('opening_qty', {
        header: 'Saldo Awal',
        cell: (info) => qtyCell(info.getValue()),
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
    columnHelper.accessor('closing_value', {
        header: 'Nilai Akhir',
        cell: (info) => toRupiah(info.getValue()),
    }),
    columnHelper.accessor('sell_price', {
        header: 'Harga Jual',
        cell: (info) => toRupiah(info.getValue()),
    }),
    columnHelper.accessor('closing_sell_value', {
        header: 'Nilai Jual Akhir',
        cell: (info) => toRupiah(info.getValue()),
    }),
] as ColumnDef<StockValuationData>[];

const defaultColumn: VisibilityState = {
    sell_price: false,
};

// v2: HPP kini tampil default; kunci baru agar cache lama (HPP tersembunyi) tidak terbawa.
const cachedColumnKey = 'stockValuationColumnVisibility.v2';
// Default digabung supaya kolom baru (mis. Harga Jual) ikut aturan default bagi cache lama.
const cachedColumn: VisibilityState = {
    ...defaultColumn,
    ...JSON.parse(localStorage.getItem(cachedColumnKey) || '{}'),
};

type SummaryCardProps = {
    icon: React.ElementType;
    iconClassName?: string;
    label: string;
    value: string;
    valueClassName?: string;
    description: string;
    onClick?: () => void;
};

const SummaryCard = ({
    icon: Icon,
    iconClassName,
    label,
    value,
    valueClassName,
    description,
    onClick,
}: SummaryCardProps) => (
    <Card
        {...(onClick && {
            role: 'button',
            tabIndex: 0,
            onClick,
            onKeyDown: (e: React.KeyboardEvent) => {
                if (e.key === 'Enter' || e.key === ' ') {
                    e.preventDefault();
                    onClick();
                }
            },
        })}
        className={cn(
            onClick &&
                'cursor-pointer transition-colors outline-none hover:border-primary/40 hover:bg-muted/30 focus-visible:ring-2 focus-visible:ring-ring',
        )}
    >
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
            {onClick && (
                <p className="mt-2 flex items-center gap-0.5 text-xs font-medium text-primary">
                    Lihat rincian item <ChevronRight className="size-3.5" />
                </p>
            )}
        </CardContent>
    </Card>
);

async function fetchDetail(url: string): Promise<BalanceDetailRow[]> {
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

    const json = (await response.json()) as { rows: BalanceDetailRow[] };

    return json.rows;
}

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
    const data = pagination?.data ?? [];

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

    // Ganti satu parameter tampilan (mode/pencarian) tanpa mengubah filter lain.
    const visitWith = (changes: Record<string, string | undefined>) => {
        const query: Record<string, unknown> = { ...params, ...changes };
        delete query.page;

        router.get(reportStockValuation.index().url, query as never, {
            preserveScroll: true,
        });
    };

    const handleSearch = (event: React.FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        const value = new FormData(event.currentTarget).get('search');
        visitWith({ search: String(value ?? '') || undefined });
    };

    // Rincian per item dimuat sekali saat modal pertama dibuka (per filter), lalu dipakai
    // bersama oleh modal Saldo Awal & Saldo Akhir; cari/halaman dilakukan di browser.
    const [detailKind, setDetailKind] = useState<BalanceKind | null>(null);
    const [detailRows, setDetailRows] = useState<BalanceDetailRow[] | null>(
        null,
    );
    const [detailError, setDetailError] = useState(false);
    const detailFor = useRef<string | null>(null);

    const loadDetail = useCallback(() => {
        const search = window.location.search;

        if (detailFor.current === search) {
            return;
        }

        detailFor.current = search;
        setDetailRows(null);
        setDetailError(false);

        fetchDetail(`${reportStockValuation.detail().url}${search}`)
            .then((rows) => {
                if (detailFor.current === search) {
                    setDetailRows(rows);
                }
            })
            .catch(() => {
                if (detailFor.current === search) {
                    detailFor.current = null;
                    setDetailError(true);
                }
            });
    }, []);

    const openDetail = (kind: BalanceKind) => {
        setDetailKind(kind);
        loadDetail();
    };

    const handleExport = () => {
        window.location.href = `${reportStockValuation.export().url}${window.location.search}`;
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={title} />

            {/* Filter data: sama dengan dashboard (lokasi, rentang tanggal, Cari). */}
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
                            onClick={() => openDetail('opening')}
                        />
                        <SummaryCard
                            icon={ArrowLeftRight}
                            label="Mutasi Barang"
                            value={`+${number(summary?.qty_in ?? 0)} / −${number(summary?.qty_out ?? 0)}`}
                            description="Unit masuk / keluar selama periode"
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
                            onClick={() => openDetail('closing')}
                        />
                        <SummaryCard
                            icon={TrendingUp}
                            iconClassName="bg-amber-500/10 text-amber-600 dark:text-amber-400"
                            label="Est. Nilai Jual"
                            value={toRupiah(
                                Number(summary?.closing_sell_value ?? 0),
                            )}
                            valueClassName="text-amber-600 dark:text-amber-400"
                            description={`Potensi margin ${toRupiah(Number(summary?.closing_sell_value ?? 0) - Number(summary?.closing_value ?? 0))}`}
                        />
                    </div>
                )}
            </DeferredData>

            <Card>
                <CardContent>
                    {/* Tampilan tabel: cari produk, kolom, ekspor. */}
                    <div className="mb-4 flex flex-col gap-2 lg:flex-row lg:items-center lg:justify-between">
                        <div className="flex flex-col gap-2 sm:flex-row sm:items-center">
                            <form
                                onSubmit={handleSearch}
                                className="flex gap-2"
                                role="search"
                            >
                                <Input
                                    key={String(params.search ?? '')}
                                    name="search"
                                    placeholder="Cari produk / SKU..."
                                    defaultValue={String(params.search ?? '')}
                                    aria-label="Cari produk atau SKU"
                                    className="sm:w-[220px]"
                                />
                                <Button
                                    type="submit"
                                    variant="outline"
                                    size="icon"
                                    aria-label="Cari produk"
                                >
                                    <Search className="h-4 w-4" />
                                </Button>
                            </form>
                        </div>

                        <div className="flex flex-wrap gap-2">
                            <ColumnVisibilityDropdown table={table} />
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

            <BalanceDetailDialog
                kind={detailKind}
                onClose={() => setDetailKind(null)}
                rows={detailRows}
                error={detailError}
                onRetry={loadDetail}
                openingLabel={`${formatDate(start_at)} 00:00`}
                closingLabel={`${formatDate(end_at)} 23:59`}
            />
        </AppLayout>
    );
};
