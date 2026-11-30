<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * IP → "private" (Heim-/Mobilanschluss) oder VPN/Proxy/Tor/Hosting über
 * ipapi.is. Die Erkennungs-Flags gibt es seit 09/2026 nur mit API-Key
 * (IPAPI_IS_KEY, Free-Account = 1000 Lookups/Tag). Ergebnisse werden
 * 30 Tage im Laravel-Cache gehalten, Bulk-Abfragen in 100er-Blöcken.
 *
 * Achtung: anders als GeoIpService verlassen hier Spieler-IPs den Server
 * (an ipapi.is) – nur für die Admin-Collusion-Ansichten verwenden.
 */
class IpReputationService
{
    private const ENDPOINT   = 'https://api.ipapi.is';
    private const BULK_MAX   = 100;
    private const CACHE_DAYS = 30;
    /** Fehler/Lücken nur kurz cachen, damit es später erneut versucht wird. */
    private const MISS_MINUTES = 60;

    public function enabled(): bool
    {
        return (string) config('services.ipapi.key') !== '';
    }

    /**
     * @param bool $fetch false = nur aus dem Cache, keine neue Abfrage
     * @return array<string, array{kind:string,label:string,detail:?string}|null>
     *         IP → Einstufung; null = unbekannt (kein Key, Tageslimit, Fehler)
     */
    public function lookupMany(iterable $ips, bool $fetch = true): array
    {
        $out = [];
        $todo = [];
        foreach ($ips as $ip) {
            if (!$ip || array_key_exists($ip, $out) || !filter_var($ip, FILTER_VALIDATE_IP)) continue;

            // LAN/reservierte Adressen braucht niemand nachzuschlagen.
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                $out[$ip] = ['kind' => 'lan', 'label' => 'LAN', 'detail' => 'private/reserved address range'];
                continue;
            }

            $cached = Cache::get($this->cacheKey($ip));
            if ($cached !== null) {
                $out[$ip] = $cached === false ? null : $cached;
            } else {
                $out[$ip] = null;
                $todo[] = $ip;
            }
        }

        if ($fetch && $todo && $this->enabled()) {
            foreach (array_chunk($todo, self::BULK_MAX) as $chunk) {
                if (!$this->takeBudget(count($chunk))) break;
                foreach ($this->fetch($chunk) as $ip => $info) {
                    $out[$ip] = $info;
                }
            }
        }

        return $out;
    }

    /** @return array<string, array|null> */
    private function fetch(array $ips): array
    {
        $result = [];
        try {
            $res = Http::timeout(8)->acceptJson()->post(self::ENDPOINT, [
                'ips' => array_values($ips),
                'key' => config('services.ipapi.key'),
            ]);
            if (!$res->successful()) {
                Log::warning('ipapi.is lookup failed', ['status' => $res->status(), 'body' => mb_substr($res->body(), 0, 300)]);
                return [];
            }
            $data = $res->json();
        } catch (\Throwable $e) {
            Log::warning('ipapi.is lookup failed: ' . $e->getMessage());
            return [];
        }

        foreach ($ips as $ip) {
            $row = $data[$ip] ?? null;
            $info = is_array($row) ? $this->classify($row) : null;
            if ($info !== null) {
                Cache::put($this->cacheKey($ip), $info, now()->addDays(self::CACHE_DAYS));
            } else {
                Cache::put($this->cacheKey($ip), false, now()->addMinutes(self::MISS_MINUTES));
            }
            $result[$ip] = $info;
        }
        return $result;
    }

    /** ipapi.is-Antwort → kind/label/detail. */
    private function classify(array $r): ?array
    {
        // Ohne Key fehlen die Flags – dann lieber "unbekannt" als falsch "private".
        if (!array_key_exists('is_vpn', $r)) return null;

        $company  = is_array($r['company'] ?? null) ? ($r['company']['name'] ?? null) : ($r['company'] ?? null);
        $country  = $r['location']['country_code'] ?? null;
        $egress   = $r['egress_service'] ?? null;
        $where    = trim(implode(', ', array_filter([$company, $country])));

        if (!empty($r['is_tor'])) {
            return ['kind' => 'tor', 'label' => 'Tor', 'detail' => $where ?: null];
        }
        if (!empty($r['is_vpn'])) {
            $svc = $r['vpn']['service'] ?? null;
            return ['kind' => 'vpn', 'label' => 'VPN', 'detail' => trim(implode(' · ', array_filter([$svc, $where]))) ?: null];
        }
        if (!empty($r['is_proxy'])) {
            return ['kind' => 'proxy', 'label' => 'Proxy', 'detail' => $where ?: null];
        }
        if (is_array($egress) && ($egress['type'] ?? null) === 'private_relay') {
            return ['kind' => 'relay', 'label' => 'Relay', 'detail' => ($egress['provider'] ?? 'private relay') . ($country ? ", $country" : '')];
        }
        if (!empty($r['is_datacenter'])) {
            $dc = $r['datacenter']['datacenter'] ?? $company;
            return ['kind' => 'hosting', 'label' => 'Hosting', 'detail' => trim(implode(', ', array_filter([$dc, $country]))) ?: null];
        }

        $label = !empty($r['is_mobile']) ? 'private (mobile)' : 'private';
        return ['kind' => 'private', 'label' => $label, 'detail' => $where ?: null];
    }

    /** Tagesbudget (UTC, wie bei ipapi.is) knapp unter dem Free-Limit halten. */
    private function takeBudget(int $n): bool
    {
        $limit = (int) config('services.ipapi.daily_limit', 950);
        $key = 'ipapi:budget:' . gmdate('Y-m-d');
        $used = (int) Cache::get($key, 0);
        if ($used + $n > $limit) {
            Log::notice('ipapi.is daily budget exhausted', ['used' => $used, 'wanted' => $n]);
            return false;
        }
        Cache::put($key, $used + $n, now()->addDays(2));
        return true;
    }

    private function cacheKey(string $ip): string
    {
        return 'ipapi:ip:' . $ip;
    }
}
