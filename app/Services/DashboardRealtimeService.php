<?php

namespace App\Services;

class DashboardRealtimeService
{
    public const TOKEN_LIFETIME = 8 * 3600;

    public function config(): ?array
    {
        $url = config('services.newzakica.url');
        $key = config('services.newzakica.realtime_key');
        $user = auth()->user();

        $entityId = $user?->entity?->id;
        if (! $url || ! $key || ! $entityId) {
            return null;
        }

        return [
            'url' => rtrim($url, '/').'/hubs/dashboard',
            'token' => $this->token((int) $entityId, (int) $user->id, $key),
        ];
    }

    private function token(int $entityId, int $userId, string $key): string
    {
        $payload = $this->base64Url(json_encode([
            'e' => $entityId,
            'u' => $userId,
            'x' => time() + self::TOKEN_LIFETIME,
        ]));

        return $payload.'.'.$this->base64Url(hash_hmac('sha256', $payload, $key, true));
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
