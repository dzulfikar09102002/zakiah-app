<?php

namespace App\Services;

use App\Models\ProductOpnameSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Layar scan SO realtime lewat hub SignalR NewZakicaPOS (/hubs/opname).
 * Setiap perubahan dikirim ke endpoint lokal NewZakicaPOS setelah respons terkirim,
 * jadi scan petugas tidak pernah menunggu atau gagal karena realtime.
 * Tanpa NEWZAKICA_INTERNAL_URL fitur ini mati dan layar kembali polling seperti biasa.
 */
class OpnameRealtimeService
{
    public const TOKEN_LIFETIME = 12 * 3600;

    public function __construct(
        protected ProductOpnameScanService $scans,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('services.newzakica.url')
            && (bool) config('services.newzakica.realtime_key')
            && (bool) config('services.newzakica.internal_url');
    }

    /**
     * @return array{url: string, token: string}|null
     */
    public function config(ProductOpnameSession $session): ?array
    {
        $user = auth()->user();

        if (! $this->enabled() || ! $user) {
            return null;
        }

        $payload = $this->base64Url(json_encode([
            'k' => 'so',
            's' => (int) $session->id,
            'e' => (int) $session->entity_id,
            'u' => (int) $user->id,
            'x' => time() + self::TOKEN_LIFETIME,
        ]));

        return [
            'url' => rtrim((string) config('services.newzakica.url'), '/').'/hubs/opname',
            'token' => $payload.'.'.$this->base64Url(hash_hmac('sha256', $payload, (string) config('services.newzakica.realtime_key'), true)),
        ];
    }

    /**
     * Scan satu produk berubah (scan, tambah manual, batal). Petugas yang angkanya bisa
     * berubah adalah semua yang pernah scan produk itu di sesi ini.
     */
    public function productChanged(int $sessionId, int $productId): void
    {
        if (! $this->enabled()) {
            return;
        }

        app()->terminating(function () use ($sessionId, $productId) {
            $items = $this->scans->liveItems($sessionId, [$productId]);
            $version = (int) $items->max('last_id');

            $employeeIds = DB::table('product_opname_session_scans')
                ->where('session_id', $sessionId)
                ->where('product_id', $productId)
                ->distinct()
                ->pluck('ins_by')
                ->map(fn ($id) => (int) $id)
                ->all();

            $counted = $this->scans->liveEmployees($sessionId, $employeeIds)->keyBy('employee_id');
            $names = DB::table('employees')->whereIn('id', $employeeIds)->get(['id', 'first_name', 'last_name'])->keyBy('id');

            $employees = collect($employeeIds)->map(fn (int $id) => [
                'employee_id' => $id,
                'name' => $counted[$id]['name'] ?? trim(($names[$id]->first_name ?? '').' '.($names[$id]->last_name ?? '')),
                'qty' => (int) ($counted[$id]['qty'] ?? 0),
                'v' => $version,
            ])->values();

            $this->push($sessionId, ['items' => $items->values(), 'employees' => $employees]);
        });
    }

    /** Status sesi berubah (mulai, tutup scan, buka lagi, selesai, batal, ubah, hapus). */
    public function statusChanged(int $sessionId): void
    {
        if (! $this->enabled()) {
            return;
        }

        app()->terminating(fn () => $this->push($sessionId, ['status' => true]));
    }

    private function push(int $sessionId, array $data): void
    {
        try {
            $body = json_encode([
                'session' => $sessionId,
                'x' => time(),
                'status' => (bool) ($data['status'] ?? false),
                'items' => $data['items'] ?? [],
                'employees' => $data['employees'] ?? [],
            ]);

            Http::timeout(1)
                ->connectTimeout(0.3)
                ->withHeaders(['X-Zk-Signature' => hash_hmac('sha256', $body, (string) config('services.newzakica.realtime_key'))])
                ->withBody($body, 'application/json')
                ->post(rtrim((string) config('services.newzakica.internal_url'), '/').'/internal/opname')
                ->throw();
        } catch (Throwable $e) {
            Log::warning('Realtime SO gagal dikirim', ['session' => $sessionId, 'error' => $e->getMessage()]);
        }
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
