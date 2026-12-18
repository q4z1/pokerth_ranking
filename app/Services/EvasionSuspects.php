<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Hinweise auf Bann-/Mute-Umgehung: neue, nicht gesperrte Accounts, die
 *  - dieselbe IP benutzt haben wie ein gebannter oder stummgeschalteter Account, oder
 *  - einen gesperrten Avatar tragen.
 *
 * Nur ein Hinweis, kein Beweis (Haushalt, Uni, VPN) – es wird nie automatisch
 * gesperrt. Gegen Rauschen: beide Accounts müssen die IP zeitnah benutzt haben
 * (WINDOW_DAYS), und IPs mit vielen Accounts (CGNAT, VPN) sowie private
 * Adressen (Webserver/Proxy) zählen nicht.
 */
class EvasionSuspects
{
    /** Nur Accounts, die höchstens so alt sind. */
    public const NEW_DAYS = 30;
    /** Höchstabstand zwischen den Sessions beider Accounts auf der IP. */
    public const WINDOW_DAYS = 14;
    /** IPs mit mehr Accounts gelten als geteilt und werden ignoriert. */
    public const MAX_IP_ACCOUNTS = 5;

    /** Sekunden; die Online-Liste lädt alle 30 s neu, die Abfrage braucht knapp 1 s. */
    private const CACHE_TTL = 120;

    public function __construct(private AvatarBlacklistService $blacklist)
    {
    }

    /**
     * @return array<int, array{avatar: bool, accounts: array<int, array{player_id: int, username: string, banned: bool, ips: array<int, string>}>}>
     *         player_id => Gründe
     */
    public function all(): array
    {
        return Cache::remember('evasion_suspects', self::CACHE_TTL, fn () => $this->compute());
    }

    private function compute(): array
    {
        $out = [];
        $new = fn () => DB::table('player as p')
            ->where('p.created', '>', DB::raw('NOW() - INTERVAL ' . self::NEW_DAYS . ' DAY'))
            ->where('p.active', '<>', ReportStats::PLAYER_BANNED)
            ->whereRaw('(p.shadow_mute_until IS NULL OR p.shadow_mute_until <= NOW())');

        $hashes = array_map('strval', array_keys($this->blacklist->hashes()));
        if ($hashes) {
            foreach ($new()->whereIn('p.avatar_hash', $hashes)->pluck('p.player_id') as $id) {
                $out[(int) $id] = ['avatar' => true, 'accounts' => []];
            }
        }

        $rows = $new()
            ->join('server_session as s', 's.player_id', '=', 'p.player_id')
            ->join('server_session as fs', 'fs.ip', '=', 's.ip')
            ->join('player as f', 'f.player_id', '=', 'fs.player_id')
            ->whereColumn('f.player_id', '<>', 'p.player_id')
            ->whereRaw('(f.active = ? OR f.shadow_mute_until > NOW())', [ReportStats::PLAYER_BANNED])
            ->whereRaw('fs.connected_at BETWEEN s.connected_at - INTERVAL ' . self::WINDOW_DAYS . ' DAY'
                . ' AND s.connected_at + INTERVAL ' . self::WINDOW_DAYS . ' DAY')
            ->distinct()
            ->get(['p.player_id', 'f.player_id as via_id', 'f.username as via', 'f.active as via_active',
                DB::raw('INET6_NTOA(s.ip) AS ip')]);

        $usable = $this->usableIps($rows->pluck('ip')->unique()->values()->all());
        foreach ($rows as $r) {
            if (!isset($usable[$r->ip])) continue;
            $id = (int) $r->player_id;
            $via = (int) $r->via_id;
            $out[$id] ??= ['avatar' => false, 'accounts' => []];
            $out[$id]['accounts'][$via] ??= [
                'player_id' => $via,
                'username'  => $r->via,
                'banned'    => (int) $r->via_active === ReportStats::PLAYER_BANNED,
                'ips'       => [],
            ];
            $out[$id]['accounts'][$via]['ips'][] = $r->ip;
        }
        foreach ($out as &$entry) $entry['accounts'] = array_values($entry['accounts']);

        return $out;
    }

    /**
     * Öffentliche IPs, die sich nicht zu viele Accounts teilen.
     *
     * @param array<int, string> $ips
     * @return array<string, true>
     */
    private function usableIps(array $ips): array
    {
        $ips = array_values(array_filter($ips, fn ($ip) => filter_var(
            preg_replace('/^::ffff:(?=\d+\.)/i', '', (string) $ip),
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        )));
        if (!$ips) return [];

        return DB::table('server_session')
            ->whereRaw('ip IN (' . implode(',', array_fill(0, count($ips), 'INET6_ATON(?)')) . ')', $ips)
            ->where('is_guest', 0)->whereNotNull('player_id')
            ->groupBy('ip')
            ->havingRaw('COUNT(DISTINCT player_id) <= ' . self::MAX_IP_ACCOUNTS)
            ->get([DB::raw('INET6_NTOA(ip) AS ip')])
            ->mapWithKeys(fn ($r) => [$r->ip => true])
            ->all();
    }
}
