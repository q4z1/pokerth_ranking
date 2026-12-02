<?php

namespace App\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Collusion / multi-seat detection for the Best Brainies Cup (bbc database).
 *
 * BBC keeps its own world: games.pos1..pos10 point to bbc.players.id, and BBC
 * game numbers have nothing to do with ranking game ids. Accounts are linked
 * to the PokerTH ranking only via the NICKNAME (bbc.players.nickname ==
 * player.username).
 *
 *  1. SHARED BBC TABLE: two BBC players in the same bbc.games row >= minTables.
 *  2. LINKAGE
 *     strong (forms a ring):
 *     - both nicks posted in the shoutbox from the same IP / browser
 *       fingerprint (fp), used by few identities and close in time
 *     - PokerTH IP pool shared (server_session + last_ip via the nickname)
 *     - same PokerTH password blob
 *     weak (evidence only, forms a ring only with includeRegistrations):
 *     - overlap involving a registration. Players and admins may register
 *       other players, so a registration IP/fp mostly says "friend".
 *  3. SHOUTBOX: posts are attributed to a BBC player via the nickname (guests)
 *     or bbc.users.name (logged-in staff). Shout nicks that are no BBC player
 *     but share an fp/IP with a ring are listed as aliases.
 *
 * Extra BBC signal: "top-2 together" = games where two ring members took
 * places 1 and 2 (that is what earns the next-step tickets).
 *
 * Reads the bbc tables over the separate `bbc` connection (DB_BBC_* in .env).
 */
class BbcCollusionDetector extends CollusionDetector
{
    /** Everything before is historical and already reviewed (Kai, 2026-11-25). */
    public const HISTORY_FLOOR = '2026-01-01 00:00:00';

    private function bbc(): \Illuminate\Database\Connection
    {
        return DB::connection('bbc');
    }

    /**
     * @param array{days?:?int,minTables?:int,ipMaxAccounts?:int,player?:?string,limit?:int,minConfidence?:?string} $opts
     * @return array{rings:array<int,array<string,mixed>>,total:int,params:array<string,mixed>}
     */
    public function detect(array $opts = []): array
    {
        $days          = isset($opts['days']) && $opts['days'] !== null ? max(1, (int) $opts['days']) : null;
        $minTables     = max(1, (int) ($opts['minTables'] ?? 2));
        $ipMaxAccounts = max(2, (int) ($opts['ipMaxAccounts'] ?? 3));
        $windowDays    = max(0, (int) ($opts['windowDays'] ?? 7));
        $windowSec     = $windowDays * 86400;
        $withRegs      = (bool) ($opts['includeRegistrations'] ?? false);
        $limit         = max(1, (int) ($opts['limit'] ?? 100));
        $focus         = trim((string) ($opts['player'] ?? ''));
        $minConfRank   = self::CONFIDENCE_ORDER[$opts['minConfidence'] ?? ''] ?? 0;
        $params        = compact('days', 'minTables', 'ipMaxAccounts', 'windowDays', 'withRegs', 'focus');
        $empty         = ['rings' => [], 'total' => 0, 'params' => $params];

        // 1) BBC games -> seat lists, pair co-presence.
        $games = $this->bbcGames($days);
        // Session logging only exists since Aug 2026 - older games cannot be checked
        // for "who was online from where".
        $sessionEpoch = (int) strtotime((string) (DB::table('server_session')->min('connected_at') ?? '2100-01-01'));
        $pairs = [];
        foreach ($games as $g) {
            $seats = $g['seats'];
            $n = count($seats);
            for ($i = 0; $i < $n; $i++) {
                for ($j = $i + 1; $j < $n; $j++) {
                    $a = min($seats[$i], $seats[$j]); $b = max($seats[$i], $seats[$j]);
                    $k = "$a-$b";
                    if (!isset($pairs[$k])) $pairs[$k] = ['a' => $a, 'b' => $b, 'tables' => 0, 'last_seen' => null, 'times' => []];
                    $pairs[$k]['tables']++;
                    if ($g['ts'] >= $sessionEpoch) $pairs[$k]['times'][] = $g['ts'];
                    if ($pairs[$k]['last_seen'] === null || $g['started'] > $pairs[$k]['last_seen']) {
                        $pairs[$k]['last_seen'] = $g['started'];
                    }
                }
            }
        }
        $pairs = array_filter($pairs, fn ($p) => $p['tables'] >= $minTables);
        if (!$pairs) return $empty;

        $ids = [];
        foreach ($pairs as $p) { $ids[$p['a']] = true; $ids[$p['b']] = true; }
        $ids = array_map('intval', array_keys($ids));

        // 2) BBC identities: nicknames, registration + shoutbox IP/fp pools.
        $nicks = $this->bbcNicknames();                       // bbc player id => nickname
        $idByNick = [];
        foreach ($nicks as $id => $nick) $idByNick[mb_strtolower($nick)] = $id;
        [$bbcIps, $bbcFps, $ipKeys, $fpKeys, $shoutCount, $sIps, $sFps] = $this->bbcPools($idByNick);

        // 3) PokerTH ranking accounts via nickname.
        $rankingId  = $this->rankingIdsByNick(array_intersect_key($nicks, array_flip($ids))); // bbc id => player_id
        $rIds       = array_values(array_unique($rankingId));
        $botIds     = $this->botIds();
        $ipByPlayer = $rIds ? $this->ipSets($rIds, $botIds) : [];
        $ipAccounts = $rIds ? $this->ipAccountCounts($ipByPlayer, $botIds) : [];
        [$pthTimes, $sessions] = $rIds ? $this->pthSessions($rIds) : [[], []];
        $pwByPlayer = $rIds ? $this->passwordHashes($rIds) : [];
        $meta       = $rIds ? $this->rankingMeta($rIds) : [];

        // 4) Edges.
        $edges = [];
        foreach ($pairs as $p) {
            $a = $p['a']; $b = $p['b'];
            $ka = "p:$a"; $kb = "p:$b";

            // Strong: both nicks POSTED from the same IP/fp (one person, two names).
            $shIp = $this->minShared($sIps[$ka] ?? [], $sIps[$kb] ?? [], $ipKeys, $windowSec);
            $shFp = $this->minShared($sFps[$ka] ?? [], $sFps[$kb] ?? [], $fpKeys, $windowSec);
            // Weak: any overlap involving a registration. Registering other
            // players is allowed, so this mostly means "registered by a friend".
            $anyIp = $this->minShared($bbcIps[$ka] ?? [], $bbcIps[$kb] ?? [], $ipKeys, $windowSec);
            $anyFp = $this->minShared($bbcFps[$ka] ?? [], $bbcFps[$kb] ?? [], $fpKeys, $windowSec);

            $ra = $rankingId[$a] ?? null; $rb = $rankingId[$b] ?? null;
            $pthIp = ['min' => null, 'shared' => []];
            $pwMatch = false;
            $conc = null;
            if ($ra !== null && $rb !== null && $ra !== $rb) {
                // PokerTH IP only counts if both used it close in time (like the BBC signals).
                $pthIp = $this->minShared($pthTimes[$ra] ?? [], $pthTimes[$rb] ?? [], $ipAccounts, $windowSec);
                $pwMatch = isset($pwByPlayer[$ra], $pwByPlayer[$rb]) && $pwByPlayer[$ra] === $pwByPlayer[$rb];
                $conc = $this->concurrentAtTable(
                    $p['times'], $nicks[$a] ?? '?', $nicks[$b] ?? '?',
                    $sessions[$ra] ?? [], $sessions[$rb] ?? [],
                    $pthTimes[$ra] ?? [], $pthTimes[$rb] ?? [], $ipAccounts, $ipMaxAccounts
                );
            }

            $linked = fn ($m) => $m !== null && $m <= $ipMaxAccounts;
            $strong = $linked($shIp['min']) || $linked($shFp['min']) || $linked($pthIp['min']) || $pwMatch || $conc !== null;
            $weak   = $linked($anyIp['min']) || $linked($anyFp['min']);
            if (!$strong && !($weak && $withRegs)) continue;

            $edges[] = [
                'a' => $a, 'b' => $b,
                'tables' => $p['tables'], 'last_seen' => $p['last_seen'],
                'shout_ip_min' => $shIp['min'], 'shout_fp_min' => $shFp['min'],
                'reg_link' => $weak && !$linked($shIp['min']) && !$linked($shFp['min']),
                'reg_min' => min($anyIp['min'] ?? PHP_INT_MAX, $anyFp['min'] ?? PHP_INT_MAX),
                'bbc_ips' => $anyIp['shared'],
                'shout_ips' => $shIp['shared'],
                'pth_ip_min' => $pthIp['min'], 'pth_ips' => $pthIp['shared'],
                'pw_match' => $pwMatch,
                'concurrent' => $conc,
                'name_similar' => $this->nameSimilar($nicks[$a] ?? '', $nicks[$b] ?? ''),
            ];
        }
        if (!$edges) return $empty;

        $rings = $this->components($edges);

        if ($focus !== '') {
            $fid = $idByNick[mb_strtolower($focus)] ?? (ctype_digit($focus) ? (int) $focus : -1);
            $rings = array_values(array_filter($rings, fn ($m) => in_array($fid, $m, true)));
        }

        $out = [];
        foreach ($rings as $memberIds) {
            $out[] = $this->describeBbcRing(
                $memberIds, $edges, $games, $nicks, $rankingId, $meta, $ipByPlayer,
                $sIps, $sFps, $ipKeys, $fpKeys, $shoutCount, $pwByPlayer, $ipMaxAccounts, $windowSec
            );
        }

        usort($out, function ($x, $y) {
            $cx = self::CONFIDENCE_ORDER[$x['confidence']] ?? 0;
            $cy = self::CONFIDENCE_ORDER[$y['confidence']] ?? 0;
            if ($cx !== $cy) return $cy <=> $cx;
            if ($x['score'] !== $y['score']) return $y['score'] <=> $x['score'];
            return strcmp((string) $y['last_seen'], (string) $x['last_seen']);
        });

        if ($minConfRank > 0) {
            $out = array_values(array_filter(
                $out,
                fn ($r) => (self::CONFIDENCE_ORDER[$r['confidence']] ?? 0) >= $minConfRank
            ));
        }

        return ['rings' => array_slice($out, 0, $limit), 'total' => count($out), 'params' => $params];
    }

    /**
     * Human-readable message when the DB user lacks a grant on the bbc tables,
     * null for any other error (which is rethrown by the caller).
     */
    public static function grantError(\Throwable $e): ?string
    {
        if ($e instanceof QueryException && in_array((int) ($e->errorInfo[1] ?? 0), [1044, 1045, 1142], true)) {
            return 'BBC database not readable - check DB_BBC_* in pthranking/.env.';
        }
        return null;
    }

    /** @return array<int,array{id:int,started:string,seats:int[]}> seats in finishing order (pos1 first) */
    private function bbcGames(?int $days): array
    {
        $cols = implode(', ', array_map(fn ($i) => "pos$i", range(1, 10)));
        $q = $this->bbc()->table('games')->selectRaw("id, started, $cols")->where('started', '>=', self::HISTORY_FLOOR);
        if ($days !== null) $q->whereRaw('started >= (NOW() - INTERVAL ? DAY)', [$days]);

        $out = [];
        foreach ($q->get() as $r) {
            $seats = [];
            for ($i = 1; $i <= 10; $i++) {
                $v = (int) $r->{"pos$i"};
                if ($v > 0 && !in_array($v, $seats, true)) $seats[] = $v;
            }
            if (count($seats) >= 2) {
                // games.started and server_session times are both Europe/Berlin local time.
                $out[] = ['id' => (int) $r->id, 'started' => (string) $r->started, 'ts' => (int) strtotime((string) $r->started), 'seats' => $seats];
            }
        }
        return $out;
    }

    /** @return array<int,string> */
    private function bbcNicknames(): array
    {
        return $this->bbc()->table('players')->pluck('nickname', 'id')
            ->mapWithKeys(fn ($n, $id) => [(int) $id => (string) $n])->all();
    }

    /**
     * Identity pools from registrations + shoutbox.
     * Identity key: "p:<bbc player id>" if the nick is a BBC player, else
     * "s:<lowercased shout nick>" (shoutbox-only alias).
     *
     * @return array{0:array,1:array,2:array,3:array,4:array,5:array,6:array}
     *   all IPs, all fps (key => [value => [first,last]]), [ip => #keys], [fp => #keys],
     *   [key => #shouts], shoutbox-only IPs, shoutbox-only fps
     */
    private function bbcPools(array $idByNick): array
    {
        $ips = []; $fps = []; $shouts = []; $sIps = []; $sFps = [];
        // pool[key][value] = [first use, last use] (unix time)
        $put = function (array &$pool, string $key, string $v, int $ts) {
            if (!isset($pool[$key][$v])) $pool[$key][$v] = [$ts, $ts];
            else $pool[$key][$v] = [min($pool[$key][$v][0], $ts), max($pool[$key][$v][1], $ts)];
        };
        $add = function (string $key, ?string $ip, ?string $fp, $at, array $skipIp, array $skipFp, bool $shout) use (&$ips, &$fps, &$sIps, &$sFps, $put) {
            $ts = $at ? (int) strtotime((string) $at) : 0;
            if ($ip !== null && !isset($skipIp[$ip]) && $this->publicIp($ip)) {
                $put($ips, $key, $ip, $ts);
                if ($shout) $put($sIps, $key, $ip, $ts);
            }
            $fp = $this->cleanFp($fp);
            if ($fp !== null && !isset($skipFp[$fp])) {
                $put($fps, $key, $fp, $ts);
                if ($shout) $put($sFps, $key, $fp, $ts);
            }
        };

        // Staff traces are collected over ALL years (more complete), the pools
        // themselves only from HISTORY_FLOOR on.
        // Staff (role a/s) register players on their behalf - those rows carry
        // the ADMIN's IP/fp and would chain the whole community together.
        // Staff traces = (a) anything a staff account posted from, (b) any IP/fp
        // that registered >= 2 nicks for the SAME game date (the public form
        // refuses that, only staff can).
        $users = $this->bbc()->table('users')->get(['id', 'name', 'role']);
        $userName = []; $staffIds = [];
        foreach ($users as $u) {
            $userName[(int) $u->id] = (string) $u->name;
            if (in_array($u->role, ['a', 's'], true)) $staffIds[(int) $u->id] = true;
        }
        $staffIp = []; $staffFp = [];
        if ($staffIds) {
            foreach ($this->bbc()->table('shout_box_messages')->whereIn('user_id', array_keys($staffIds))
                ->select('ip', 'fp')->distinct()->cursor() as $r) {
                if ($r->ip !== null) $staffIp[$r->ip] = true;
                if (($fp = $this->cleanFp($r->fp)) !== null) $staffFp[$fp] = true;
            }
        }
        foreach ($this->bbc()->select(
            'SELECT ip FROM registrations WHERE ip IS NOT NULL GROUP BY game_date_id, ip HAVING COUNT(DISTINCT player_id) >= 2'
        ) as $r) $staffIp[$r->ip] = true;
        foreach ($this->bbc()->select(
            "SELECT fp FROM registrations WHERE fp IS NOT NULL AND fp <> '' GROUP BY game_date_id, fp HAVING COUNT(DISTINCT player_id) >= 2"
        ) as $r) if (($fp = $this->cleanFp($r->fp)) !== null) $staffFp[$fp] = true;

        foreach ($this->bbc()->table('registrations')->where('created_at', '>=', self::HISTORY_FLOOR)
            ->select('player_id', 'ip', 'fp', 'created_at')->cursor() as $r) {
            $add('p:' . (int) $r->player_id, $r->ip, $r->fp, $r->created_at, $staffIp, $staffFp, false);
        }

        foreach ($this->bbc()->table('shout_box_messages')->where('created_at', '>=', self::HISTORY_FLOOR)
            ->select('user_id', 'nickname', 'ip', 'fp', 'created_at')->cursor() as $r) {
            $uid  = $r->user_id !== null ? (int) $r->user_id : null;
            $nick = $uid !== null && isset($userName[$uid]) ? $userName[$uid] : (string) $r->nickname;
            $nick = mb_strtolower(trim($nick));
            if ($nick === '' || in_array($nick, ['null', 'undefined'], true)) continue;
            $key = isset($idByNick[$nick]) ? 'p:' . $idByNick[$nick] : 's:' . $nick;
            $shouts[$key] = ($shouts[$key] ?? 0) + 1;
            // Staff traces are dropped for everyone, staff included: admins post
            // from shared tooling/servers and would chain each other. Staff stay
            // linkable through the PokerTH IP pool and the password.
            $add($key, $r->ip, $r->fp, $r->created_at, $staffIp, $staffFp, true);
        }

        $count = function (array $pool) {
            $c = [];
            foreach ($pool as $key => $set) foreach ($set as $v => $_) $c[$v] = ($c[$v] ?? 0) + 1;
            return $c;
        };
        return [$ips, $fps, $count($ips), $count($fps), $shouts, $sIps, $sFps];
    }

    /**
     * Both identities used the value within $windowSec of each other.
     * ISPs hand dynamic IPs to someone else after a while, and common devices
     * collide on the fingerprint - only use close in time is a real link.
     */
    private function near(array $ia, array $ib, int $windowSec): bool
    {
        $gap = max($ia[0], $ib[0]) - min($ia[1], $ib[1]); // <= 0 means overlapping use
        return $gap <= $windowSec;
    }

    /**
     * PokerTH sessions of the ranking accounts.
     *
     * @return array{0:array<int,array<string,array{int,int}>>,1:array<int,array<int,array{ip:string,from:int,to:int}>>}
     *   [player_id => [ip => [first, last]]] (sessions + last_ip at last_login),
     *   [player_id => list of sessions]
     */
    private function pthSessions(array $ids): array
    {
        $times = []; $sessions = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            foreach (DB::select(
                "SELECT player_id, INET6_NTOA(ip) AS ip, connected_at, disconnected_at FROM server_session
                  WHERE player_id IN ($ph) AND ip IS NOT NULL",
                $chunk
            ) as $r) {
                if ($r->ip === null || !$this->usableIp($r->ip)) continue;
                $from = (int) strtotime((string) $r->connected_at);
                // Open sessions (crash, still online): assume at most 3 hours.
                $to = $r->disconnected_at !== null ? (int) strtotime((string) $r->disconnected_at) : $from + 3 * 3600;
                $pid = (int) $r->player_id;
                $sessions[$pid][] = ['ip' => $r->ip, 'from' => $from, 'to' => $to];
                // [first, last, #sessions]
                $cur = $times[$pid][$r->ip] ?? null;
                $times[$pid][$r->ip] = $cur === null ? [$from, $to, 1] : [min($cur[0], $from), max($cur[1], $to), $cur[2] + 1];
            }
            foreach (DB::table('player')->whereIn('player_id', $chunk)->where('last_ip', '<>', '')
                ->get(['player_id', 'last_ip', 'last_login']) as $r) {
                if (!$this->usableIp($r->last_ip)) continue;
                $pid = (int) $r->player_id;
                $ts = $r->last_login ? (int) strtotime((string) $r->last_login) : 0;
                $cur = $times[$pid][$r->last_ip] ?? null;
                $times[$pid][$r->last_ip] = $cur === null ? [$ts, $ts, 1] : [min($cur[0], $ts), max($cur[1], $ts), $cur[2]];
            }
        }
        return [$times, $sessions];
    }

    /**
     * At a shared BBC table, was one of the two connected from the SAME IP as
     * the other at that moment, or from an IP that otherwise belongs to the
     * other (rare IP, used by <= $ipMax accounts)? One person seating two nicks
     * from two devices / connections shows exactly this.
     *
     * @param int[] $times start times of the shared BBC games (since session logging)
     * @return array{games:int,example:string}|null
     */
    private function concurrentAtTable(
        array $times, string $nickA, string $nickB, array $sesA, array $sesB,
        array $ipsA, array $ipsB, array $ipAccounts, int $ipMax
    ): ?array {
        if (!$times || !$sesA || !$sesB) return null;
        $rare = fn ($ip) => ($ipAccounts[$ip] ?? PHP_INT_MAX) <= $ipMax;
        // Online around the table start: from 30 min before to 30 min after.
        $activeAt = fn (array $ses, int $t) => array_values(array_filter(
            $ses, fn ($s) => $s['from'] <= $t + 1800 && $s['to'] >= $t - 1800
        ));

        // The partner must have used that IP within 60 days of the game (no ISP
        // recycling) and more often than the player himself - otherwise it is
        // the player's own IP that the partner merely touched once.
        $partnerWin = 60 * 86400;
        $theirs = fn (string $ip, array $own, array $partner, int $t) => isset($partner[$ip]) && $rare($ip)
            && $this->near([$t, $t], $partner[$ip], $partnerWin)
            && ($partner[$ip][2] ?? 0) > ($own[$ip][2] ?? 0);
        $hits = 0; $example = null; $ips = [];
        foreach ($times as $t) {
            $onA = $activeAt($sesA, $t);
            $onB = $activeAt($sesB, $t);
            if (!$onA || !$onB) continue;

            $hit = null;
            foreach ($onA as $x) foreach ($onB as $y) {
                if ($x['ip'] === $y['ip'] && $rare($x['ip'])) { $hit = "both on {$x['ip']}"; $hitIp = $x['ip']; break 2; }
            }
            if ($hit === null) foreach ($onA as $x) {
                if ($theirs($x['ip'], $ipsA, $ipsB, $t)) { $hit = "$nickA on {$nickB}'s IP {$x['ip']}"; $hitIp = $x['ip']; break; }
            }
            if ($hit === null) foreach ($onB as $y) {
                if ($theirs($y['ip'], $ipsB, $ipsA, $t)) { $hit = "$nickB on {$nickA}'s IP {$y['ip']}"; $hitIp = $y['ip']; break; }
            }
            if ($hit !== null) {
                $hits++;
                $ips[$hitIp] = true;
                $example ??= date('Y-m-d H:i', $t) . ': ' . $hit;
            }
        }
        return $hits ? ['games' => $hits, 'example' => $example, 'ips' => array_keys($ips)] : null;
    }

    /** Only public addresses: docker/LAN (e.g. 172.30.0.6 = proxy) would link everyone. */
    private function publicIp(string $ip): bool
    {
        return $this->usableIp($ip)
            && (bool) filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    }

    private function cleanFp(?string $fp): ?string
    {
        $fp = trim((string) $fp);
        return $fp === '' || in_array(strtolower($fp), ['null', 'undefined'], true) ? null : $fp;
    }

    /** Shared values of two sets + the lowest number of identities using one of them. */
    private function minShared(array $a, array $b, array $counts, int $windowSec): array
    {
        $shared = [];
        foreach (array_intersect_key($a, $b) as $v => $_) {
            if ($this->near($a[$v], $b[$v], $windowSec)) $shared[] = $v;
        }
        $min = null;
        foreach ($shared as $v) {
            $c = $counts[$v] ?? PHP_INT_MAX;
            $min = $min === null ? $c : min($min, $c);
        }
        return ['min' => $min, 'shared' => $shared];
    }

    /**
     * BBC id => ranking player_id, matched by nickname. Ranking usernames are
     * partly stored HTML-escaped, so raw and escaped forms are both tried.
     *
     * @param array<int,string> $nicks bbc id => nickname
     * @return array<int,int>
     */
    private function rankingIdsByNick(array $nicks): array
    {
        if (!$nicks) return [];
        $variants = [];
        foreach ($nicks as $n) {
            $variants[$n] = true;
            $variants[htmlspecialchars($n, ENT_QUOTES)] = true;
        }
        $byNick = [];
        foreach (array_chunk(array_keys($variants), 500) as $chunk) {
            foreach (DB::table('player')->whereIn('username', $chunk)->get(['player_id', 'username']) as $r) {
                $byNick[mb_strtolower(html_entity_decode($r->username, ENT_QUOTES))] = (int) $r->player_id;
            }
        }
        $out = [];
        $missing = [];
        foreach ($nicks as $id => $n) {
            $k = mb_strtolower($n);
            if (isset($byNick[$k])) $out[$id] = $byNick[$k];
            else $missing[$id] = $n;
        }

        // Self-deleted accounts (username now deleted_<id>): the original nick
        // lives on in suspended_nicknames. Without this, a deleted nick loses
        // its PokerTH IPs/password and drops out of its ring.
        if ($missing) {
            $variants = [];
            foreach ($missing as $n) { $variants[] = $n; $variants[] = htmlspecialchars($n, ENT_QUOTES); }
            $deleted = [];
            foreach ($this->deletedIdsByNick($variants) as $k => $pid) {
                $deleted[mb_strtolower(html_entity_decode($k, ENT_QUOTES))] = $pid;
            }
            foreach ($missing as $id => $n) {
                $k = mb_strtolower($n);
                if (isset($deleted[$k])) $out[$id] = $deleted[$k];
            }
        }
        return $out;
    }

    private function rankingMeta(array $ids): array
    {
        $out = [];
        foreach (DB::table('player')->whereIn('player_id', $ids)->get(['player_id', 'username', 'last_login', 'active']) as $r) {
            $out[(int) $r->player_id] = $r;
        }
        $this->markDeleted($out);
        return $out;
    }

    private function describeBbcRing(
        array $memberIds, array $edges, array $games, array $nicks, array $rankingId, array $meta,
        array $ipByPlayer, array $bbcIps, array $bbcFps, array $ipKeys, array $fpKeys,
        array $shoutCount, array $pwByPlayer, int $ipMax, int $windowSec
    ): array {
        sort($memberIds);
        $set = array_fill_keys($memberIds, true);

        $lastSeen = null; $pwMatch = false; $nameSim = false;
        $ips = []; $links = []; $maxStrong = 0; $strongPoints = 0; $weakLinks = 0; $concurrent = false;
        $ok = fn ($v) => $v !== null && $v <= $ipMax;
        foreach ($edges as $e) {
            if (!isset($set[$e['a']], $set[$e['b']])) continue;
            $strong = [];
            if ($ok($e['shout_fp_min'])) $strong[] = "shoutbox fingerprint ({$e['shout_fp_min']})";
            if ($ok($e['shout_ip_min'])) $strong[] = "shoutbox IP ({$e['shout_ip_min']})";
            if ($ok($e['pth_ip_min']))   $strong[] = "PokerTH IP ({$e['pth_ip_min']})";
            if ($e['pw_match'])          $strong[] = 'password';
            if ($e['concurrent'] !== null) {
                $c = $e['concurrent'];
                $strong[] = "same table from shared IP ({$c['games']}×, e.g. {$c['example']})";
                // One occurrence can be a household / friend helping out; repeated = pattern.
                if ($c['games'] >= 2) $concurrent = true;
            }
            $via = $strong;
            if ($e['reg_link']) { $via[] = "registration IP/fp (weak, {$e['reg_min']})"; $weakLinks++; }
            if ($e['name_similar']) $via[] = 'similar nick';

            $maxStrong = max($maxStrong, count($strong) + ($strong && $e['name_similar'] ? 1 : 0));
            $strongPoints += count($strong);
            $links[] = [
                'a' => $nicks[$e['a']] ?? '?', 'b' => $nicks[$e['b']] ?? '?',
                'tables' => $e['tables'], 'via' => $via, 'weak_only' => !$strong,
            ];
            $lastSeen = $lastSeen === null ? $e['last_seen'] : max($lastSeen, $e['last_seen']);
            $pwMatch  = $pwMatch || $e['pw_match'];
            $nameSim  = $nameSim || $e['name_similar'];
            // Every IP behind a link, so the VPN / proxy / private check sees them.
            foreach ($e['pth_ips'] as $ip) $ips[$ip] = true;
            foreach ($e['shout_ips'] as $ip) $ips[$ip] = true;
            foreach ($e['concurrent']['ips'] ?? [] as $ip) $ips[$ip] = true;
            if ($strong) foreach ($e['bbc_ips'] as $ip) $ips[$ip] = true;
        }
        // Strong evidence first in the list.
        usort($links, fn ($x, $y) => $x['weak_only'] <=> $y['weak_only'] ?: $y['tables'] <=> $x['tables']);

        // Shared tables + top-2 finishes among ring members, BBC stats per member.
        $tables = 0; $top2 = 0;
        $stats = array_fill_keys($memberIds, ['games' => 0, 'wins' => 0, 'top2' => 0]);
        foreach ($games as $g) {
            $inRing = array_values(array_filter($g['seats'], fn ($s) => isset($set[$s])));
            foreach ($inRing as $s) {
                $stats[$s]['games']++;
                $pos = array_search($s, $g['seats'], true);
                if ($pos === 0) $stats[$s]['wins']++;
                if ($pos <= 1) $stats[$s]['top2']++;
            }
            if (count($inRing) >= 2) {
                $tables++;
                if (count($g['seats']) >= 2 && isset($set[$g['seats'][0]], $set[$g['seats'][1]])) $top2++;
            }
        }

        // Password groups (same letter = same PokerTH password).
        $hashCount = [];
        foreach ($memberIds as $id) {
            $h = isset($rankingId[$id]) ? ($pwByPlayer[$rankingId[$id]] ?? null) : null;
            if ($h !== null) $hashCount[$h] = ($hashCount[$h] ?? 0) + 1;
        }
        $pwGroupOf = [];
        foreach ($hashCount as $h => $c) {
            if ($c >= 2) $pwGroupOf[$h] = chr(65 + min(25, count($pwGroupOf)));
        }

        // Shoutbox-only aliases: shout nicks (no BBC player) that POSTED from a
        // rare fp/IP a ring member also posted from, close in time.
        $aliases = [];
        $aliasKeys = array_unique(array_merge(array_keys($bbcFps), array_keys($bbcIps)));
        foreach ($aliasKeys as $key) {
            if ($key[0] !== 's') continue;
            $hit = null;
            foreach ($memberIds as $id) {
                foreach ([[$bbcFps, $fpKeys], [$bbcIps, $ipKeys]] as [$pool, $counts]) {
                    foreach ($pool[$key] ?? [] as $v => $iv) {
                        $mv = $pool["p:$id"][$v] ?? null;
                        if ($mv !== null && ($counts[$v] ?? 0) <= $ipMax && $this->near($iv, $mv, $windowSec)) {
                            $hit = $nicks[$id] ?? '?';
                            break 3;
                        }
                    }
                }
            }
            if ($hit !== null) $aliases[] = ['nickname' => substr($key, 2), 'shouts' => $shoutCount[$key] ?? 0, 'linked_to' => $hit];
        }

        $members = [];
        foreach ($memberIds as $id) {
            $rid = $rankingId[$id] ?? null;
            $m = $rid !== null ? ($meta[$rid] ?? null) : null;
            $h = $rid !== null ? ($pwByPlayer[$rid] ?? null) : null;
            $members[] = [
                'bbc_id'     => $id,
                'nickname'   => $nicks[$id] ?? '?',
                'player_id'  => $rid,
                'username'   => ($m !== null && $m->deleted) ? ($nicks[$id] ?? $m->nickname) : ($m->username ?? ($nicks[$id] ?? '?')),
                'account'    => $m->username ?? null,
                'exists'     => $m !== null,
                'deleted'    => $m !== null && $m->deleted,
                'banned'     => $m !== null && ($m->deleted ? (bool) $m->was_banned : (int) $m->active === self::BANNED),
                'last_login' => $m->last_login ?? null,
                'pth_ips'    => $rid !== null ? count($ipByPlayer[$rid] ?? []) : 0,
                'bbc_ips'    => count($bbcIps["p:$id"] ?? []),
                'fps'        => count($bbcFps["p:$id"] ?? []),
                'shouts'     => $shoutCount["p:$id"] ?? 0,
                'games'      => $stats[$id]['games'],
                'wins'       => $stats[$id]['wins'],
                'top2'       => $stats[$id]['top2'],
                'pw_group'   => $h !== null ? ($pwGroupOf[$h] ?? null) : null,
            ];
        }
        usort($members, fn ($a, $b) => $b['top2'] <=> $a['top2'] ?: $b['games'] <=> $a['games']);

        // high   = same password, seated from a shared IP at >= 2 shared tables,
        //          or two independent strong signals on one pair
        // medium = one strong signal (shoutbox IP/fp, PokerTH IP)
        // review = only registration overlap (registering others is allowed)
        $confidence = ($pwMatch || $concurrent || $maxStrong >= 2) ? 'high' : ($strongPoints > 0 ? 'medium' : 'review');

        // Evidence dominates, tables only break ties within a level.
        $score = 10 * $strongPoints + ($pwMatch ? 10 : 0) + ($concurrent ? 10 : 0) + ($nameSim ? 3 : 0) + $weakLinks
            + 2 * $top2 + (int) round(sqrt($tables));

        return [
            'members'        => $members,
            'size'           => count($memberIds),
            'shared_tables'  => $tables,
            'top2_together'  => $top2,
            'last_seen'      => $lastSeen,
            'shared_ips'     => $sharedList = array_values(array_slice(array_keys($ips), 0, 20)),
            // PokerTH sessions only: shoutbox/registration IPs have no times here.
            'ip_gaps'        => $this->ipTimeGaps($sharedList, array_values(array_intersect_key($rankingId, array_flip($memberIds)))),
            'pw_match'       => $pwMatch,
            'name_similar'   => $nameSim,
            'shout_aliases'  => array_slice($aliases, 0, 30),
            'links'          => $links,
            'confidence'     => $confidence,
            'score'          => $score,
        ];
    }
}
