import { ChevronLeft, ChevronRight, Search } from 'lucide-react';
import { useDeferredValue, useMemo, useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogCancel,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { useIsMobile } from '@/hooks/use-mobile';
import { cn, toRupiah } from '@/lib/utils';

/** [produk, sku, satuan, hpp, qty saldo awal, qty saldo akhir], urut nama produk. */
export type BalanceDetailRow = [string, string, string, number, number, number];

export type BalanceKind = 'opening' | 'closing';

type Props = {
    kind: BalanceKind | null;
    onClose: () => void;
    rows: BalanceDetailRow[] | null;
    error: boolean;
    onRetry: () => void;
    openingLabel: string;
    closingLabel: string;
};

const PER_PAGE = 20;

const number = (value: number) => value.toLocaleString('id-ID');

type Item = {
    name: string;
    sku: string;
    unit: string;
    hpp: number;
    qty: number;
    value: number;
};

export default function BalanceDetailDialog({
    kind,
    onClose,
    rows,
    error,
    onRetry,
    openingLabel,
    closingLabel,
}: Props) {
    const isMobile = useIsMobile();
    const open = kind !== null;
    const title =
        kind === 'closing' ? 'Rincian Saldo Akhir' : 'Rincian Saldo Awal';
    const position = kind === 'closing' ? closingLabel : openingLabel;

    const body = kind && (
        <DetailBody
            key={kind}
            kind={kind}
            rows={rows}
            error={error}
            onRetry={onRetry}
        />
    );

    if (isMobile) {
        return (
            <Sheet open={open} onOpenChange={(v) => !v && onClose()}>
                <SheetContent
                    side="bottom"
                    className="h-[92dvh] gap-0 rounded-t-xl p-0"
                >
                    <SheetHeader className="border-b p-4 pr-10">
                        <SheetTitle>{title}</SheetTitle>
                        <SheetDescription>Posisi {position}</SheetDescription>
                    </SheetHeader>
                    {body}
                </SheetContent>
            </Sheet>
        );
    }

    return (
        <Dialog open={open} onOpenChange={(v) => !v && onClose()}>
            <DialogContent className="flex h-[85vh] flex-col gap-0 p-0 sm:max-w-4xl">
                <DialogHeader className="border-b p-6 pr-10 pb-4">
                    <DialogTitle>{title}</DialogTitle>
                    <DialogDescription>Posisi {position}</DialogDescription>
                </DialogHeader>
                <DialogCancel />
                {body}
            </DialogContent>
        </Dialog>
    );
}

function DetailBody({
    kind,
    rows,
    error,
    onRetry,
}: {
    kind: BalanceKind;
    rows: BalanceDetailRow[] | null;
    error: boolean;
    onRetry: () => void;
}) {
    const [search, setSearch] = useState('');
    const [page, setPage] = useState(1);
    const deferredSearch = useDeferredValue(search);

    // Hanya item yang punya saldo pada posisi ini (qty ≠ 0), sama dengan isi kartu.
    const items = useMemo<Item[]>(() => {
        const qtyIndex = kind === 'opening' ? 4 : 5;

        return (rows ?? [])
            .filter((row) => row[qtyIndex] !== 0)
            .map(([name, sku, unit, hpp, ...qty]) => {
                const value = qty[qtyIndex - 4];

                return { name, sku, unit, hpp, qty: value, value: value * hpp };
            });
    }, [rows, kind]);

    const filtered = useMemo(() => {
        const term = deferredSearch.trim().toLowerCase();

        if (!term) {
            return items;
        }

        return items.filter(
            (item) =>
                item.name.toLowerCase().includes(term) ||
                item.sku.toLowerCase().includes(term),
        );
    }, [items, deferredSearch]);

    const total = useMemo(
        () =>
            filtered.reduce(
                (acc, item) => ({
                    qty: acc.qty + item.qty,
                    value: acc.value + item.value,
                }),
                { qty: 0, value: 0 },
            ),
        [filtered],
    );

    const pageCount = Math.max(1, Math.ceil(filtered.length / PER_PAGE));
    const currentPage = Math.min(page, pageCount);
    const pageItems = filtered.slice(
        (currentPage - 1) * PER_PAGE,
        currentPage * PER_PAGE,
    );
    const isSearching = deferredSearch.trim() !== '';

    if (error) {
        return (
            <div className="flex flex-1 flex-col items-center justify-center gap-3 p-6 text-sm text-muted-foreground">
                Gagal memuat rincian.
                <Button variant="outline" size="sm" onClick={onRetry}>
                    Coba lagi
                </Button>
            </div>
        );
    }

    return (
        <>
            <div className="flex flex-col gap-2 border-b px-4 py-3 sm:flex-row sm:items-center sm:justify-between sm:px-6">
                <div className="relative sm:w-72">
                    <Search className="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground" />
                    <Input
                        value={search}
                        onChange={(e) => {
                            setSearch(e.target.value);
                            setPage(1);
                        }}
                        placeholder="Cari produk / SKU..."
                        aria-label="Cari produk atau SKU"
                        className="pl-8"
                        disabled={!rows}
                    />
                </div>
                <p className="text-xs text-muted-foreground">
                    Nilai = qty × HPP produk saat ini
                </p>
            </div>

            <div className="min-h-0 flex-1 overflow-y-auto">
                {!rows ? (
                    <div className="space-y-2 p-4 sm:px-6">
                        {Array.from({ length: 8 }).map((_, i) => (
                            <Skeleton key={i} className="h-10 w-full" />
                        ))}
                    </div>
                ) : pageItems.length === 0 ? (
                    <p className="p-6 text-center text-sm text-muted-foreground">
                        {isSearching
                            ? 'Tidak ada item yang cocok.'
                            : 'Tidak ada item dengan saldo pada posisi ini.'}
                    </p>
                ) : (
                    <>
                        {/* Mobile: daftar ringkas, tidak perlu geser ke samping. */}
                        <ul className="divide-y sm:hidden">
                            {pageItems.map((item, i) => (
                                <li
                                    key={`${item.sku}-${item.unit}-${i}`}
                                    className="flex items-start justify-between gap-3 px-4 py-3"
                                >
                                    <div className="min-w-0">
                                        <p className="text-sm leading-snug font-medium">
                                            {item.name}
                                        </p>
                                        <p className="text-xs text-muted-foreground">
                                            {item.sku} · {item.unit}
                                        </p>
                                    </div>
                                    <div className="shrink-0 text-right">
                                        <p className="text-sm font-semibold tabular-nums">
                                            {toRupiah(item.value)}
                                        </p>
                                        <p
                                            className={cn(
                                                'text-xs text-muted-foreground tabular-nums',
                                                item.qty < 0 &&
                                                    'font-medium text-destructive',
                                            )}
                                        >
                                            {number(item.qty)} ×{' '}
                                            {toRupiah(item.hpp)}
                                        </p>
                                    </div>
                                </li>
                            ))}
                        </ul>

                        {/* Desktop: tabel seperti Excel agar mudah dicocokkan. */}
                        <table className="hidden w-full text-sm sm:table">
                            <thead className="sticky top-0 bg-background shadow-[0_1px_0_var(--border)]">
                                <tr className="text-left text-xs text-muted-foreground">
                                    <th className="px-6 py-2 font-medium">
                                        Produk
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        SKU
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Satuan
                                    </th>
                                    <th className="px-3 py-2 text-right font-medium">
                                        Qty
                                    </th>
                                    <th className="px-3 py-2 text-right font-medium">
                                        HPP
                                    </th>
                                    <th className="px-6 py-2 text-right font-medium">
                                        Nilai
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {pageItems.map((item, i) => (
                                    <tr key={`${item.sku}-${item.unit}-${i}`}>
                                        <td className="px-6 py-2">
                                            {item.name}
                                        </td>
                                        <td className="px-3 py-2 text-muted-foreground">
                                            {item.sku}
                                        </td>
                                        <td className="px-3 py-2">
                                            {item.unit}
                                        </td>
                                        <td
                                            className={cn(
                                                'px-3 py-2 text-right tabular-nums',
                                                item.qty < 0 &&
                                                    'font-medium text-destructive',
                                            )}
                                        >
                                            {number(item.qty)}
                                        </td>
                                        <td className="px-3 py-2 text-right tabular-nums">
                                            {toRupiah(item.hpp)}
                                        </td>
                                        <td className="px-6 py-2 text-right tabular-nums">
                                            {toRupiah(item.value)}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </>
                )}
            </div>

            {/* TOTAL selalu terlihat; tanpa pencarian angkanya sama dengan kartu. */}
            <div className="border-t bg-muted/40 px-4 py-3 sm:px-6">
                <div className="flex items-center justify-between gap-3">
                    <div className="text-sm">
                        <p className="font-semibold">
                            {isSearching ? 'Total hasil cari' : 'Total'}
                        </p>
                        <p className="text-xs text-muted-foreground tabular-nums">
                            {rows
                                ? `${number(filtered.length)} item · ${number(total.qty)} unit`
                                : 'Memuat...'}
                        </p>
                    </div>
                    <p className="text-lg font-bold tabular-nums">
                        {rows ? toRupiah(total.value) : '-'}
                    </p>
                </div>
                {rows && pageCount > 1 && (
                    <div className="mt-2 flex items-center justify-end gap-2 text-xs text-muted-foreground">
                        <span className="tabular-nums">
                            Hal. {currentPage} / {pageCount}
                        </span>
                        <Button
                            variant="outline"
                            size="icon"
                            className="size-8"
                            disabled={currentPage <= 1}
                            onClick={() => setPage(currentPage - 1)}
                            aria-label="Halaman sebelumnya"
                        >
                            <ChevronLeft className="size-4" />
                        </Button>
                        <Button
                            variant="outline"
                            size="icon"
                            className="size-8"
                            disabled={currentPage >= pageCount}
                            onClick={() => setPage(currentPage + 1)}
                            aria-label="Halaman berikutnya"
                        >
                            <ChevronRight className="size-4" />
                        </Button>
                    </div>
                )}
            </div>
        </>
    );
}
