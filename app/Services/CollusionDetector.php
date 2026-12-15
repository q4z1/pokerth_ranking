<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Finds "black sheep": accounts controlled by ONE person that sit together at
 * RANKED tables (self-collusion / multiple seats at one sit-and-go, chip
 * dumping between a person's own nicks).
 *
 * Method, calibrated on a real multi-seat case (Nov 2026) where one operator
 * put several of their own nicks at the same ranked table:
 *
 *  1. IP-POOL LINKAGE instead of "same IP in the same game". An operator uses a
 *     different connection/VPN per seat, and the opposing seat's IP is only
 *     known to the game server, never recorded in the game itself. Across ALL
 *     sessions (server_session.ip) plus player.last_ip the IP pool overlaps
 *     though - this is also what the dashboard's player page shows as "related
 *     accounts".
 *
 *  2. SHARED RANKED TABLE. Only once two IP-linked accounts repeatedly sat at
 *     the same game_has_player.game_idgame is it manipulation - two household
 *     members at different tables are not. Casual / non-ranked tables do not
 *     count (only game_has_player is the ranked history).
 *
 *  3. BOOSTERS. Same password (AES blob, see listener::ranking_password_sql)
 *     or a very similar nick strengthen "one person"; an IP used by only a few
 *     accounts is private (strong), one used by many is public/VPN (weak,
 *     CGNAT/university).
 *
 * A shared IP stays an indication, not proof: the command lists candidates,
 * the human makes the call (kickban / void points).
 */
class CollusionDetector
{
    /** Webclient proxy + loopback: would otherwise link completely unrelated accounts. */
    /** Loopback; dazu kommen die Webclient-Proxy-IPs aus PTH_PROXY_IPS (.env). */
    private const LOOPBACK_IPS = ['127.0.0.1', '::ffff:127.0.0.1', '::1'];

    private const BOT_NICKS = ['bbcbot'];

    protected const BANNED = 4; // ReportStats::PLAYER_BANNED

    /**
     * Indirect linkage (see identityRoots): only IPs this rare (or a shared
     * password) chain accounts into one identity, so CGNAT/VPN-exit pools
     * cannot snowball into giant rings.
     */
    protected const IDENTITY_MAX_ACCOUNTS = 3;

    /**
     * A SIMPLE password (see simplePassword) shared by more accounts than
     * this (globally) is ignored as a coincidence. Complex passwords always
     * count - many accounts on one complex password is one operator (Kai).
     */
    protected const MAX_PW_GROUP = 6;

    /**
     * Anonymous IPs (ipapi.is kind): VPN exits are shared by thousands of
     * customers, but few PokerTH players use any given provider, so they
     * look "rare" to the account count. Fall patcher/crusader/Sleepy Wonder
     * (2026-12-03): one Mullvad exit each, 17 h / 41 days apart, chained
     * three people into one ring.
     * NOT 'hosting': a datacenter IP used by 2-3 accounts is usually one
     * person's own VPS/WireGuard (Rogue -> PokerHT), commercial VPN exits
     * come back as 'vpn'.
     */
    protected const WEAK_IP_KINDS = ['vpn', 'proxy', 'tor', 'relay'];

    /**
     * Weak IPs only link two identities when they share at least this many
     * DIFFERENT ones (one exit = coincidence; Adis_Abeba hit the Bauer Otte /
     * Dee Jay person on two different NordVPN exits). A single weak IP never
     * forms a ring edge on its own.
     */
    protected const MIN_WEAK_IPS = 2;

    /**
     * ...or when two accounts were on ONE such exit within this many hours
     * (online at the same time - King Kicker ring: Miss Deal / Pair Of Nuts
     * on the same NordVPN exit as King Kicker at 0 h).
     */
    protected const WEAK_IP_CONCURRENT_HOURS = 1;

    /** ip => true for shared IPs classified as anonymous in this run. */
    protected array $weakIps = [];

    /** Weak IPs link identities up to this many accounts per IP (= ipMaxAccounts). */
    protected int $weakIpMax = 12;

    /** "ip|a|b" (a < b) => true: both accounts used the weak IP concurrently. */
    protected array $weakConcurrent = [];

    /** Base words that make a password trivial (also with digits appended). */
    private const COMMON_PW = [
        'password', 'passwort', 'pass', 'qwerty', 'qwertz', 'azerty', 'abc', 'abcd', 'abcdef',
        'poker', 'pokerth', 'test', 'hallo', 'hello', 'admin', 'welcome', 'letmein', 'iloveyou',
        'love', 'secret', 'geheim', 'asdf', 'asdfgh', 'yxcvbnm', 'zxcvbnm', 'master', 'dragon',
        'monkey', 'football', 'fussball', 'start', 'user', 'guest', 'default', 'changeme', 'root', 'login',
    ];

    /**
     * The two expensive queries (co-table pairs over live + LIST_SEASONS
     * archived seasons ~7 s, global IP account counts) do not depend on the
     * time window, so they are cached for an hour. Ban state, ranks,
     * passwords and the per-window table counts stay live. 'fresh' => true
     * (refresh button) rebuilds them.
     */
    protected const CACHE_TTL = 3600;

    /**
     * The season switch copies game_has_player to pokerth_seasons.<season>_…
     * and empties the live table. The ring list reads the live table plus
     * this many archived seasons (all of them ~50 s, 3 seasons ~3 s); a
     * player search reads ALL seasons, restricted to the accounts linked to
     * that player.
     */
    protected const LIST_SEASONS = 4;

    /** Max accounts pulled in when expanding a searched player's links. */
    private const FOCUS_MAX_ACCOUNTS = 300;

    /**
     * Link hops for a player search. 2 was too few: in the list a ring is any
     * chain of linked seats (Saxe -> Sleepy Wonder -> patcher -> crusader).
     */
    private const FOCUS_MAX_HOPS = 6;

    /** game_has_player tables the current run reads (live first). */
    private array $ghpTables = ['game_has_player'];

    /** Confidence ordering for the --confidence filter (higher = stronger). */
    protected const CONFIDENCE_ORDER = ['review' => 1, 'medium' => 2, 'high' => 3];

    /**
     * @param array{days?:?int,minTables?:int,ipMaxAccounts?:int,player?:string|int|null,limit?:int,minConfidence?:?string} $opts
     * @return array{rings:array<int,array<string,mixed>>,total:int,params:array<string,mixed>}
     */
    public function detect(array $opts = []): array
    {
        $days          = isset($opts['days']) && $opts['days'] !== null ? max(1, (int) $opts['days']) : null;
        $minTables     = max(1, (int) ($opts['minTables'] ?? 2));
        $ipMaxAccounts = max(2, (int) ($opts['ipMaxAccounts'] ?? 12));
        $limit         = max(1, (int) ($opts['limit'] ?? 100));
        $focusId       = $this->resolvePlayer($opts['player'] ?? null);
        $minConfRank   = self::CONFIDENCE_ORDER[$opts['minConfidence'] ?? ''] ?? 0;
        $fresh         = (bool) ($opts['fresh'] ?? false);

        $botIds = $this->botIds();

        // Focus (player search): every season since 2021, but only among the
        // accounts linked to that player. The time window does not apply.
        $focusMode = $focusId !== null && $focusId > 0;
        $this->ghpTables = $this->gamePlayerTables($focusMode ? null : self::LIST_SEASONS);
        if ($focusMode) $days = null;

        // 1) Pairs that sat at the same ranked table >= minTables times.
        //    The focus does NOT filter here - otherwise members that only link
        //    to the focus account through a third party (e.g. the central nick)
        //    would be lost. It is applied to the finished rings instead.
        //    Always over the FULL history: the time window only decides which
        //    rings were active recently (see below), never who belongs to them -
        //    otherwise a recent ring loses the older nicks of the same person.
        $linked = $focusMode ? $this->linkedAccounts($focusId, $ipMaxAccounts, $botIds) : [];
        $pairs = $focusMode
            ? $this->coTablePairs($minTables, $botIds, $linked)
            : $this->cachedPairs($minTables, $botIds, $fresh);
        if (!$pairs) {
            return ['rings' => [], 'total' => 0, 'params' => $this->params($days, $minTables, $ipMaxAccounts, $focusId)];
        }

        // Collect the candidate player set.
        $ids = [];
        // Pairs are packed strings "p1|p2|tables|last_seen" (memory: 3 seasons
        // are ~150k pairs; as objects they hit the 128 MB PHP limit).
        foreach ($pairs as $row) {
            [$a, $b] = explode('|', $row, 3);
            $ids[(int) $a] = true; $ids[(int) $b] = true;
        }
        $ids = array_map('intval', array_keys($ids));
        // Search: the linked accounts without a shared table still chain the
        // identity (Rogue + Peekaboo only link through three such accounts).
        // In the list they are in $ids anyway via tables with other players.
        if ($linked) $ids = array_values(array_unique(array_merge($ids, $linked)));

        $ipByPlayer = $this->ipSets($ids, $botIds);          // player_id => [ip => true]
        $ipAccounts = $this->cachedIpAccountCounts($ipByPlayer, $botIds, $fresh); // ip => #distinct accounts (global)
        $pwByPlayer = $this->passwordHashes($ids);           // player_id => sha256(plaintext) | null
        $meta       = $this->playerMeta($ids);               // player_id => {username,last_login,active}
        $this->markDeleted($meta);                           // + deleted / nickname / was_banned
        $this->weakIps = $this->classifyWeakIps($ipByPlayer, $ipAccounts, $ipMaxAccounts);
        $this->weakIpMax = $ipMaxAccounts;
        $this->weakConcurrent = $this->weakConcurrentPairs($ipByPlayer);

        // Identity clusters: accounts chained by rare IPs / same password,
        // regardless of tables. Two seats of one person often share no IP with
        // EACH OTHER (separate VPN per seat), only with the person's main nicks.
        $identity = $this->identityRoots($ids, $ipByPlayer, $ipAccounts, $pwByPlayer);

        // 2) Only IP-linked (or password-equal) pairs become edges - directly,
        //    or indirectly through the same identity cluster.
        $edges = [];
        $edgeKey = [];
        foreach ($pairs as $row) {
            [$a, $b, $pTables, $pLast] = explode('|', $row);
            $a = (int) $a; $b = (int) $b;
            $sharedIps = array_keys(array_intersect_key($ipByPlayer[$a] ?? [], $ipByPlayer[$b] ?? []));

            // Only non-anonymous IPs count as direct IP linkage.
            $minAccts = null;
            $weakShared = [];
            foreach ($sharedIps as $ip) {
                if (isset($this->weakIps[$ip])) { $weakShared[] = $ip; continue; }
                $n = $ipAccounts[$ip] ?? PHP_INT_MAX;
                $minAccts = $minAccts === null ? $n : min($minAccts, $n);
            }
            // "private enough" = at least one shared IP used by few accounts.
            $ipLinked = $minAccts !== null && $minAccts <= $ipMaxAccounts;

            $pwMatch = isset($pwByPlayer[$a], $pwByPlayer[$b])
                && $pwByPlayer[$a] !== null && $pwByPlayer[$a] === $pwByPlayer[$b];

            $sameIdentity = isset($identity[$a], $identity[$b]) && $identity[$a] === $identity[$b];
            // Shared VPN exits only count once the identities are joined
            // (>= MIN_WEAK_IPS different exits, see identityRoots).
            $vpnLinked = !$ipLinked && !$pwMatch && $sameIdentity && $weakShared;
            $indirect = !$ipLinked && !$pwMatch && !$vpnLinked && $sameIdentity;
            if (!$ipLinked && !$pwMatch && !$vpnLinked && !$indirect) {
                continue; // table overlap without linkage -> not a candidate
            }

            $nameSim = $this->nameSimilar($meta[$a]->nickname ?? '', $meta[$b]->nickname ?? '');

            $edges[] = [
                'a' => $a, 'b' => $b,
                'tables' => (int) $pTables,
                'last_seen' => $pLast !== '' ? $pLast : null,
                'shared_ips' => $ipLinked ? $sharedIps : ($vpnLinked ? $weakShared : []),
                'min_ip_accounts' => $ipLinked ? $minAccts : null,
                'ip_linked' => $ipLinked,
                'vpn_linked' => $vpnLinked,
                'pw_match' => $pwMatch,
                'name_similar' => $nameSim,
                'indirect' => $indirect,
            ];
            $edgeKey["$a-$b"] = true;
        }

        // Link-only edges inside an identity cluster between accounts that have
        // table edges: they join e.g. the two indirectly linked seats with the
        // main nicks they share IPs with, and carry those IPs / pw into the ring.
        $byRoot = [];
        foreach ($edges as $e) {
            foreach ([$e['a'], $e['b']] as $n) {
                if (isset($identity[$n])) $byRoot[$identity[$n]][$n] = true;
            }
        }
        foreach ($byRoot as $set) {
            $nodes = array_keys($set);
            sort($nodes);
            $cnt = count($nodes);
            if ($cnt < 2 || $cnt > 50) continue;
            for ($i = 0; $i < $cnt; $i++) {
                for ($j = $i + 1; $j < $cnt; $j++) {
                    $a = $nodes[$i]; $b = $nodes[$j];
                    if (isset($edgeKey["$a-$b"])) continue;
                    $shared = []; $weak = [];
                    foreach (array_intersect_key($ipByPlayer[$a] ?? [], $ipByPlayer[$b] ?? []) as $ip => $_) {
                        if (($ipAccounts[$ip] ?? PHP_INT_MAX) > self::IDENTITY_MAX_ACCOUNTS) continue;
                        if (isset($this->weakIps[$ip])) $weak[] = $ip; else $shared[] = $ip;
                    }
                    $pw = isset($pwByPlayer[$a], $pwByPlayer[$b]) && $pwByPlayer[$a] === $pwByPlayer[$b];
                    if (!$shared && !$pw && !$weak) continue;
                    $min = null;
                    foreach ($shared as $ip) $min = $min === null ? $ipAccounts[$ip] : min($min, $ipAccounts[$ip]);
                    $edges[] = [
                        'a' => $a, 'b' => $b,
                        'tables' => 0,
                        'last_seen' => null,
                        'shared_ips' => array_merge($shared, $weak),
                        'min_ip_accounts' => $min,
                        'ip_linked' => (bool) $shared,
                        'vpn_linked' => !$shared && !$pw,
                        'pw_match' => $pw,
                        'name_similar' => $this->nameSimilar($meta[$a]->nickname ?? '', $meta[$b]->nickname ?? ''),
                        'indirect' => false,
                        'link_only' => true,
                    ];
                }
            }
        }
        if (!$edges) {
            return ['rings' => [], 'total' => 0, 'params' => $this->params($days, $minTables, $ipMaxAccounts, $focusId)];
        }

        // 3) Connected components of the edges = rings.
        $rings = $this->components($edges);

        // Focus: keep only the ring that contains the requested account.
        if ($focusId !== null) {
            $rings = array_values(array_filter($rings, fn ($m) => in_array($focusId, $m, true)));
        }

        // Current season ranking per member (for prioritisation).
        $ranking = $this->rankingInfo($ids);

        // Describe + score the rings.
        $out = [];
        foreach ($rings as $memberIds) {
            $ring = $this->describeRing($memberIds, $edges, $meta, $ipByPlayer, $ipAccounts, $pwByPlayer, $ranking, $days, $botIds);
            // Time window: keep the ring only if >= 2 members shared a ranked
            // table inside it.
            if ($days !== null && $ring['shared_tables'] < 1) continue;
            $out[] = $ring;
        }

        // Sort by priority: best (lowest) member rank first - a ring with a
        // top-ranked player hurts the leaderboard most. Rings without any
        // ranked member go last; ties break on collusion score, then recency.
        usort($out, function ($x, $y) {
            $rx = $x['top_rank'] ?? PHP_INT_MAX;
            $ry = $y['top_rank'] ?? PHP_INT_MAX;
            if ($rx !== $ry) return $rx <=> $ry;                 // lower rank first
            if ($x['score'] !== $y['score']) return $y['score'] <=> $x['score']; // higher score first
            return strcmp((string) $y['last_seen'], (string) $x['last_seen']);   // more recent first
        });

        // Confidence filter (keep rings at or above the requested level).
        if ($minConfRank > 0) {
            $out = array_values(array_filter(
                $out,
                fn ($r) => (self::CONFIDENCE_ORDER[$r['confidence']] ?? 0) >= $minConfRank
            ));
        }

        $total = count($out);

        return [
            'rings'  => array_slice($out, 0, $limit),
            'total'  => $total,
            'params' => $this->params($days, $minTables, $ipMaxAccounts, $focusId),
        ];
    }

    /** Co-table pairs over $this->ghpTables, cached (packed strings, see coTablePairs). */
    private function cachedPairs(int $minTables, array $botIds, bool $fresh): array
    {
        // Table set in the key: a season switch yields a new key by itself.
        $key = 'collusion:pairs:' . $minTables . ':' . implode(',', $botIds) . ':' . md5(implode(',', $this->ghpTables));
        if ($fresh) Cache::forget($key);
        return Cache::remember($key, self::CACHE_TTL, fn () => $this->listPairs($minTables, $botIds));
    }

    /**
     * Global account count per IP, cached as one ip => count map. IPs not in
     * the cache yet (new sessions) are counted on the fly and merged in.
     */
    private function cachedIpAccountCounts(array $ipByPlayer, array $botIds, bool $fresh): array
    {
        $key = 'collusion:ipcounts:' . implode(',', $botIds);
        $cached = $fresh ? [] : (array) Cache::get($key, []);

        $missing = [];
        foreach ($ipByPlayer as $pid => $set) {
            foreach ($set as $ip => $_) {
                if (!isset($cached[$ip])) $missing[$pid][$ip] = true;
            }
        }
        if ($missing || $fresh) {
            $cached = array_merge($cached, $this->ipAccountCounts($missing, $botIds));
            Cache::put($key, $cached, self::CACHE_TTL);
        }

        $out = [];
        foreach ($ipByPlayer as $set) {
            foreach ($set as $ip => $_) $out[$ip] = $cached[$ip];
        }
        return $out;
    }

    /**
     * game_has_player tables to read: the live table plus the newest
     * $seasons archived seasons (null = all).
     *
     * @return string[]
     */
    protected function gamePlayerTables(?int $seasons): array
    {
        $archived = [];
        try {
            $archived = array_map(fn ($r) => 'pokerth_seasons.`' . $r->t . '`', DB::select(
                "SELECT TABLE_NAME AS t FROM information_schema.TABLES
                  WHERE TABLE_SCHEMA = 'pokerth_seasons'
                    AND TABLE_NAME REGEXP '^[0-9]{4}_[0-9]+_game_has_player$'
                  ORDER BY TABLE_NAME DESC"
            ));
        } catch (\Throwable $e) {
            // no access to the seasons schema: live table only
        }
        if ($seasons !== null) $archived = array_slice($archived, 0, $seasons);
        return array_merge(['game_has_player'], $archived);
    }

    /**
     * Ring-list pairs: live season (self-join) + permanent aggregates of the
     * archived seasons in $this->ghpTables (collusion_pair_archive), summed
     * per pair. ~2 s instead of ~7 s for a self-join over all five tables.
     *
     * @return string[] packed "p1|p2|tables|last_seen"
     */
    private function listPairs(int $minTables, array $botIds): array
    {
        $seasons = [];
        foreach ($this->ghpTables as $tbl) {
            if (preg_match('/`(\d{4}_\d+)_game_has_player`$/', $tbl, $m)) $seasons[] = $m[1];
        }
        if (!$seasons || !$this->ensureArchive($seasons)) {
            return $this->coTablePairs($minTables, $botIds); // fallback: raw tables
        }

        // Live part: only games after the newest archived season (games that
        // were still running at the switch are counted in that archive).
        $liveFrom = (int) DB::selectOne(
            "SELECT COALESCE(MAX(game_idgame), 0) AS m FROM pokerth_seasons.`{$seasons[0]}_game_has_player`"
        )->m;

        $botPh = implode(',', array_fill(0, count($botIds), '?'));
        $sPh   = implode(',', array_fill(0, count($seasons), '?'));
        $out = [];
        foreach (DB::cursor(
            "SELECT p1, p2, SUM(tables) AS tables, MAX(last_seen) AS last_seen FROM (
                SELECT p1, p2, tables, last_seen FROM collusion_pair_archive WHERE season IN ($sPh)
                UNION ALL
                SELECT a.player_idplayer, b.player_idplayer, COUNT(DISTINCT a.game_idgame), MAX(a.start_time)
                  FROM game_has_player a
                  JOIN game_has_player b ON b.game_idgame = a.game_idgame AND b.player_idplayer > a.player_idplayer
                 WHERE a.game_idgame > ?
                 GROUP BY a.player_idplayer, b.player_idplayer
             ) u
             WHERE p1 NOT IN ($botPh) AND p2 NOT IN ($botPh)
             GROUP BY p1, p2
            HAVING tables >= ?",
            array_merge($seasons, [$liveFrom], $botIds, $botIds, [$minTables])
        ) as $p) {
            $out[] = $p->p1 . '|' . $p->p2 . '|' . $p->tables . '|' . ($p->last_seen ?? '');
        }
        return $out;
    }

    /**
     * Makes sure collusion_pair_archive holds the pair aggregates of these
     * archived seasons (finished seasons never change: built once, kept
     * until they drop out of the list window).
     *
     * Each game is counted in ONE season: the one whose game-id range it
     * started in (>= the season's first finished game). Games without
     * end_time survive every switch and were copied into every later
     * snapshot again - this rule counts them once.
     */
    private function ensureArchive(array $seasons): bool
    {
        try {
            $built = DB::table('collusion_archive_season')->pluck('season')->all();
        } catch (\Throwable $e) {
            return false; // migration not run
        }
        if (!array_diff($seasons, $built)) return true;

        return (bool) Cache::lock('collusion:archive-build', 600)->block(300, function () use ($seasons) {
            $built = DB::table('collusion_archive_season')->pluck('season')->all();
            foreach (array_diff($seasons, $built) as $season) {
                if (!preg_match('/^\d{4}_\d+$/', $season)) continue;
                $tbl = "pokerth_seasons.`{$season}_game_has_player`";
                $from = (int) DB::selectOne("SELECT COALESCE(MIN(game_idgame), 0) AS m FROM $tbl WHERE end_time IS NOT NULL")->m;
                DB::table('collusion_pair_archive')->where('season', $season)->delete();
                DB::statement(
                    "INSERT INTO collusion_pair_archive (season, p1, p2, tables, last_seen)
                     SELECT ?, a.player_idplayer, b.player_idplayer, COUNT(DISTINCT a.game_idgame), MAX(a.start_time)
                       FROM $tbl a
                       JOIN $tbl b ON b.game_idgame = a.game_idgame AND b.player_idplayer > a.player_idplayer
                      WHERE a.game_idgame >= ?
                      GROUP BY a.player_idplayer, b.player_idplayer",
                    [$season, $from]
                );
                DB::table('collusion_archive_season')->insert([
                    'season'   => $season,
                    'pairs'    => DB::table('collusion_pair_archive')->where('season', $season)->count(),
                    'built_at' => now(),
                ]);
            }
            // Seasons that left the list window: free the space.
            $old = DB::table('collusion_archive_season')->whereNotIn('season', $seasons)->pluck('season')->all();
            if ($old) {
                DB::table('collusion_pair_archive')->whereIn('season', $old)->delete();
                DB::table('collusion_archive_season')->whereIn('season', $old)->delete();
            }
            return true;
        });
    }

    /**
     * Pairs at the same ranked table (self-join) over $this->ghpTables.
     * Several tables are merged into an indexed temporary table first; with
     * $onlyIds only those accounts' rows are loaded.
     *
     * @return string[] packed "p1|p2|tables|last_seen"
     */
    private function coTablePairs(int $minTables, array $botIds, ?array $onlyIds = null): array
    {
        $botPh = implode(',', array_fill(0, count($botIds), '?'));
        $pairSql = function (string $tbl) use ($botPh) {
            return "SELECT a.player_idplayer AS p1, b.player_idplayer AS p2,
                           COUNT(DISTINCT a.game_idgame) AS tables, MAX(a.start_time) AS last_seen
                      FROM $tbl a
                      JOIN $tbl b
                        ON b.game_idgame = a.game_idgame
                       AND b.player_idplayer > a.player_idplayer
                     WHERE a.player_idplayer NOT IN ($botPh) AND b.player_idplayer NOT IN ($botPh)
                     GROUP BY a.player_idplayer, b.player_idplayer
                    HAVING tables >= ?";
        };
        $bind = array_merge($botIds, $botIds, [$minTables]);

        $pack = function (string $sql) use ($bind): array {
            $out = [];
            foreach (DB::cursor($sql, $bind) as $p) {
                $out[] = $p->p1 . '|' . $p->p2 . '|' . $p->tables . '|' . ($p->last_seen ?? '');
            }
            return $out;
        };

        if ($onlyIds === null && count($this->ghpTables) === 1) {
            return $pack($pairSql('game_has_player'));
        }
        if ($onlyIds !== null && count($onlyIds) < 2) return [];

        $tmp = 'tmp_collusion_ghp';
        DB::statement("DROP TEMPORARY TABLE IF EXISTS $tmp");
        DB::statement("CREATE TEMPORARY TABLE $tmp (
            game_idgame INT NOT NULL, player_idplayer INT NOT NULL, start_time DATETIME NULL,
            KEY g (game_idgame, player_idplayer)) ENGINE=InnoDB");
        try {
            foreach ($this->ghpTables as $tbl) {
                if ($onlyIds === null) {
                    DB::statement("INSERT INTO $tmp SELECT game_idgame, player_idplayer, start_time FROM $tbl");
                } else {
                    foreach (array_chunk($onlyIds, 500) as $chunk) {
                        $ph = implode(',', array_fill(0, count($chunk), '?'));
                        DB::statement(
                            "INSERT INTO $tmp SELECT game_idgame, player_idplayer, start_time FROM $tbl WHERE player_idplayer IN ($ph)",
                            $chunk
                        );
                    }
                }
            }
            // A game running during the season switch sits in both the
            // archive and the live table: COUNT(DISTINCT game) absorbs it.
            return $pack($pairSql($tmp));
        } finally {
            DB::statement("DROP TEMPORARY TABLE IF EXISTS $tmp");
        }
    }

    /**
     * Accounts linked to $focusId (incl. itself): up to FOCUS_MAX_HOPS hops over private IPs
     * (<= $ipMax accounts) and identical passwords (groups <= 6).
     *
     * @return int[]
     */
    private function linkedAccounts(int $focusId, int $ipMax, array $botIds): array
    {
        $found = [$focusId => true];
        $frontier = [$focusId];
        for ($hop = 0; $hop < self::FOCUS_MAX_HOPS && $frontier && count($found) < self::FOCUS_MAX_ACCOUNTS; $hop++) {
            $next = [];
            $ipSets = $this->ipSets($frontier, $botIds);
            $counts = $this->ipAccountCounts($ipSets, $botIds);
            $ips = array_keys(array_filter($counts, fn ($c) => $c >= 2 && $c <= $ipMax));
            foreach (array_chunk($ips, 500) as $chunk) {
                $in = implode(',', array_fill(0, count($chunk), 'INET6_ATON(?)'));
                foreach (DB::select("SELECT DISTINCT player_id FROM server_session WHERE ip IN ($in) AND player_id IS NOT NULL", $chunk) as $r) {
                    $next[(int) $r->player_id] = true;
                }
                $ph = implode(',', array_fill(0, count($chunk), '?'));
                foreach (DB::select("SELECT player_id FROM player WHERE last_ip IN ($ph)", $chunk) as $r) {
                    $next[(int) $r->player_id] = true;
                }
            }
            // Same password blob, only for small groups (big ones = trivial pw).
            $pws = DB::table('player')->whereIn('player_id', $frontier)->whereNotNull('password')
                ->distinct()->pluck('password')->all();
            if ($pws) {
                $members = DB::table('player')->whereIn('password', $pws)->get(['player_id', 'password']);
                $size = [];
                foreach ($members as $r) $size[$r->password] = ($size[$r->password] ?? 0) + 1;
                $key = $this->aesKey();
                $usable = [];
                foreach ($size as $blob => $n) {
                    if ($n <= self::MAX_PW_GROUP) { $usable[$blob] = true; continue; }
                    $pt = $key !== null ? openssl_decrypt($blob, 'aes-128-ecb', $key, OPENSSL_RAW_DATA) : false;
                    if ($pt !== false && $pt !== '' && !$this->simplePassword($pt)) $usable[$blob] = true;
                }
                foreach ($members as $r) {
                    if (isset($usable[$r->password])) $next[(int) $r->player_id] = true;
                }
            }
            foreach ($botIds as $b) unset($next[$b]);
            $frontier = array_keys(array_diff_key($next, $found));
            foreach ($frontier as $id) {
                if (count($found) >= self::FOCUS_MAX_ACCOUNTS) break;
                $found[$id] = true;
            }
        }
        return array_keys($found);
    }

    /** player_id => set of its IPs (last_ip + all session IPs), proxy/loopback removed. */
    protected function ipSets(array $ids, array $botIds): array
    {
        $out = array_fill_keys($ids, []);
        $idPh = implode(',', array_fill(0, count($ids), '?'));

        foreach (DB::select(
            "SELECT player_id, last_ip FROM player WHERE player_id IN ($idPh) AND last_ip <> ''",
            $ids
        ) as $r) {
            if ($this->usableIp($r->last_ip)) $out[(int) $r->player_id][$r->last_ip] = true;
        }

        foreach (DB::select(
            "SELECT DISTINCT player_id, INET6_NTOA(ip) AS ip FROM server_session
              WHERE player_id IN ($idPh) AND ip IS NOT NULL",
            $ids
        ) as $r) {
            if ($r->ip !== null && $this->usableIp($r->ip)) $out[(int) $r->player_id][$r->ip] = true;
        }

        return $out;
    }

    /** For each IP seen: how many distinct accounts use it globally (last_ip + sessions). */
    protected function ipAccountCounts(array $ipByPlayer, array $botIds): array
    {
        $ips = [];
        foreach ($ipByPlayer as $set) foreach ($set as $ip => $_) $ips[$ip] = true;
        $ips = array_keys($ips);
        if (!$ips) return [];

        $counts = [];
        // In chunks so the IN() list stays bounded.
        foreach (array_chunk($ips, 500) as $chunk) {
            $in     = implode(',', array_fill(0, count($chunk), 'INET6_ATON(?)'));
            $botPh  = implode(',', array_fill(0, count($botIds), '?'));
            $acc = [];
            foreach (DB::select(
                "SELECT INET6_NTOA(ip) AS ip, player_id FROM server_session
                  WHERE ip IN ($in) AND player_id IS NOT NULL AND player_id NOT IN ($botPh)",
                array_merge($chunk, $botIds)
            ) as $r) {
                $acc[$r->ip][(int) $r->player_id] = true;
            }
            $likePh = implode(',', array_fill(0, count($chunk), '?'));
            foreach (DB::select(
                "SELECT last_ip AS ip, player_id FROM player
                  WHERE last_ip IN ($likePh) AND player_id NOT IN ($botPh)",
                array_merge($chunk, $botIds)
            ) as $r) {
                $acc[$r->ip][(int) $r->player_id] = true;
            }
            foreach ($chunk as $ip) $counts[$ip] = isset($acc[$ip]) ? count($acc[$ip]) : 0;
        }
        return $counts;
    }

    /**
     * player_id => sha256(plaintext password) | null. Plaintext is never
     * returned. A password used by more than MAX_PW_GROUP accounts in the
     * whole player table is a trivial one (largest group: 92 accounts) and
     * yields null - it proves nothing about one person.
     */
    protected function passwordHashes(array $ids): array
    {
        $key = $this->aesKey();
        if ($key === null || !$ids) return [];
        $idPh = implode(',', array_fill(0, count($ids), '?'));
        $rows = DB::select(
            "SELECT player_id, password FROM player WHERE player_id IN ($idPh) AND password IS NOT NULL",
            $ids
        );

        // Global group size per blob (ECB: same password = same bytes).
        $size = [];
        $blobs = array_values(array_unique(array_map(fn ($r) => $r->password, $rows)));
        foreach (array_chunk($blobs, 500) as $chunk) {
            foreach (DB::table('player')->whereIn('password', $chunk)
                ->groupBy('password')->selectRaw('password, COUNT(*) AS n')->get() as $g) {
                $size[$g->password] = (int) $g->n;
            }
        }

        $out = [];
        foreach ($rows as $r) {
            $pt = openssl_decrypt($r->password, 'aes-128-ecb', $key, OPENSSL_RAW_DATA);
            if ($pt === false || $pt === '') { $out[(int) $r->player_id] = null; continue; }
            $trivial = ($size[$r->password] ?? 0) > self::MAX_PW_GROUP && $this->simplePassword($pt);
            $out[(int) $r->player_id] = $trivial ? null : hash('sha256', $pt);
        }
        return $out;
    }

    /**
     * Syntactically simple password: short, one character class, a common
     * word with digits/punctuation appended, or a keyboard/number sequence.
     * Evaluated in memory only; the plaintext is never stored or returned.
     */
    protected function simplePassword(string $pw): bool
    {
        $len = mb_strlen($pw);
        if ($len < 6) return true;
        if (preg_match('/^(.)\1*$/u', $pw)) return true;
        $classes = (int) preg_match('/[a-z]/', $pw) + (int) preg_match('/[A-Z]/', $pw)
                 + (int) preg_match('/\d/', $pw) + (int) preg_match('/[^a-zA-Z\d]/', $pw);
        if ($classes <= 1 && $len < 10) return true;
        $base = strtolower((string) preg_replace('/[\d!.?_-]+$/', '', $pw));
        if ($base === '' || in_array($base, self::COMMON_PW, true)) return true;
        foreach (['0123456789', 'abcdefghijklmnopqrstuvwxyz', 'qwertzuiop', 'qwertyuiop', 'asdfghjkl', 'yxcvbnm', 'zxcvbnm'] as $seq) {
            if (mb_strlen($base) >= 4 && str_contains($seq, $base)) return true;
        }
        return false;
    }

    /**
     * Current season ranking per player: position (like PlayerController - the
     * number of non-deleted accounts with final_score >= theirs), score and
     * season games. The position is computed once over all scores instead of a
     * count query per player.
     *
     * @return array<int,array{rank:?int,score:?int,games:?int}>
     */
    protected function rankingInfo(array $ids): array
    {
        $idPh = implode(',', array_fill(0, count($ids), '?'));
        $rows = DB::select("SELECT player_id, final_score, season_games FROM player_ranking WHERE player_id IN ($idPh)", $ids);
        if (!$rows) return [];

        // All scores of the rankable (non-deleted) accounts, ascending.
        $scores = array_map('intval', DB::table('player_ranking')
            ->where('username', 'NOT LIKE', 'deleted_%')
            ->orderBy('final_score')->pluck('final_score')->all());
        $total = count($scores);

        $out = [];
        foreach ($rows as $r) {
            $score = (int) $r->final_score;
            // position = number of scores >= score = total - (first index with score >= score).
            $rank = $total - $this->lowerBound($scores, $score);
            $out[(int) $r->player_id] = [
                'rank'  => $rank > 0 ? $rank : 1,
                'score' => $score,
                'games' => (int) $r->season_games,
            ];
        }
        return $out;
    }

    /** Index of the first element >= $x in the ascending-sorted $a. */
    protected function lowerBound(array $a, int $x): int
    {
        $lo = 0; $hi = count($a);
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi, 2);
            if ($a[$mid] < $x) $lo = $mid + 1; else $hi = $mid;
        }
        return $lo;
    }

    /**
     * Adds to every meta row: nickname (original nick, also for deleted
     * accounts), deleted (bool), was_banned (bool, deleted accounts only).
     */
    protected function markDeleted(array &$meta): void
    {
        $deleted = $this->deletedNicks(array_keys($meta), $meta);
        $banned  = $this->bannedBeforeDeletion(array_keys($deleted));
        foreach ($meta as $id => $m) {
            $isDel = isset($deleted[$id]);
            $m->deleted    = $isDel;
            $m->nickname   = $isDel ? ($deleted[$id] !== '' ? $deleted[$id] : $m->username) : $m->username;
            $m->was_banned = $isDel && ($banned[$id] ?? false);
        }
    }

    private function playerMeta(array $ids): array
    {
        $idPh = implode(',', array_fill(0, count($ids), '?'));
        $out = [];
        foreach (DB::select(
            "SELECT player_id, username, last_login, active FROM player WHERE player_id IN ($idPh)",
            $ids
        ) as $r) {
            $out[(int) $r->player_id] = $r;
        }
        // Hard-deleted accounts (player row gone, games still there): stub
        // them as deleted so markDeleted() recovers the nick.
        foreach ($ids as $id) {
            $id = (int) $id;
            if (!isset($out[$id])) {
                $out[$id] = (object) ['player_id' => $id, 'username' => 'deleted_' . $id, 'last_login' => null, 'active' => 0];
            }
        }
        return $out;
    }

    private function describeRing(array $memberIds, array $edges, array $meta, array $ipByPlayer, array $ipAccounts, array $pwByPlayer, array $ranking, ?int $days, array $botIds): array
    {
        sort($memberIds);
        $set = array_fill_keys($memberIds, true);

        // Password groups: members whose password blob is shared by >= 2 members
        // of THIS ring get a group letter (A, B, …). Same letter = same password.
        $hashCount = [];
        foreach ($memberIds as $id) {
            $h = $pwByPlayer[$id] ?? null;
            if ($h !== null) $hashCount[$h] = ($hashCount[$h] ?? 0) + 1;
        }
        $pwGroupOf = [];
        foreach ($memberIds as $id) {
            $h = $pwByPlayer[$id] ?? null;
            if ($h !== null && ($hashCount[$h] ?? 0) >= 2 && !isset($pwGroupOf[$h])) {
                $n = count($pwGroupOf);
                $pwGroupOf[$h] = $n < 26 ? chr(65 + $n) : 'A' . ($n - 25);
            }
        }

        $lastSeen = null; $pwMatch = false; $nameSim = false; $minAccts = null;
        $ips = []; $indirect = []; $vpnPairs = [];
        foreach ($edges as $e) {
            if (!isset($set[$e['a']], $set[$e['b']])) continue;
            if (!empty($e['vpn_linked'])) {
                $vpnPairs[] = [($meta[$e['a']]->nickname ?? '?'), ($meta[$e['b']]->nickname ?? '?'), count($e['shared_ips'])];
            }
            if (!empty($e['indirect'])) {
                $indirect[] = [($meta[$e['a']]->nickname ?? '?'), ($meta[$e['b']]->nickname ?? '?'), $e['tables']];
            }
            if ($e['last_seen'] !== null) {
                $lastSeen = $lastSeen === null ? $e['last_seen'] : max($lastSeen, $e['last_seen']);
            }
            $pwMatch  = $pwMatch || $e['pw_match'];
            $nameSim  = $nameSim || $e['name_similar'];
            if ($e['min_ip_accounts'] !== null) {
                $minAccts = $minAccts === null ? $e['min_ip_accounts'] : min($minAccts, $e['min_ip_accounts']);
            }
            foreach ($e['shared_ips'] as $ip) $ips[$ip] = true;
        }

        // Number of ranked tables where >= 2 ring members sat together.
        $tablesTotal = $this->ringSharedTables($memberIds, $days, $botIds);   // inside the window
        $tablesAll   = $days === null ? $tablesTotal : $this->ringSharedTables($memberIds, null, $botIds);

        // Shared tables of the last 72 h (live, not from the pair cache).
        $recent = $this->recentSharedGames($memberIds, 72);
        if ($recent && ($lastSeen === null || $recent[0]['start_time'] > $lastSeen)) {
            $lastSeen = $recent[0]['start_time'];
        }

        // Score: tables dominate, linkage strength modulates.
        $score = $tablesTotal
            + ($pwMatch ? 5 : 0)
            + ($nameSim ? 3 : 0)
            + ($minAccts !== null && $minAccts <= 3 ? 3 : 0)
            + count($memberIds); // larger rings = more systematic

        $members = [];
        $topRank = null; // best (lowest) rank in the ring
        foreach ($memberIds as $id) {
            $m = $meta[$id] ?? null;
            $r = $ranking[$id] ?? null;
            $isDel = (bool) ($m->deleted ?? false);
            // Deleted accounts keep the rank of their (still existing)
            // player_ranking row: it is what made the ring matter, and a
            // null rank would push the ring to the very end of the list.
            $rank = $r['rank'] ?? null;
            if ($rank !== null) $topRank = $topRank === null ? $rank : min($topRank, $rank);
            $h = $pwByPlayer[$id] ?? null;
            $members[] = [
                'player_id'  => $id,
                'username'   => $m->nickname ?? $m->username ?? '?',
                'account'    => $m->username ?? null,
                'deleted'    => $isDel,
                'last_login' => $m->last_login ?? null,
                'banned'     => $m !== null && ($isDel ? (bool) $m->was_banned : (int) $m->active === self::BANNED),
                'ips'        => count($ipByPlayer[$id] ?? []),
                'rank'       => $rank,
                'score'      => $r['score'] ?? null,
                'games'      => $r['games'] ?? null,
                'pw_group'   => $h !== null ? ($pwGroupOf[$h] ?? null) : null,
            ];
        }

        // Members: best rank first, unranked last.
        usort($members, fn ($a, $b) => ($a['rank'] ?? PHP_INT_MAX) <=> ($b['rank'] ?? PHP_INT_MAX));

        return [
            'members'       => $members,
            'size'          => count($memberIds),
            'shared_tables' => $tablesTotal,
            'shared_tables_all' => $tablesAll,
            'last_seen'     => $lastSeen,
            'recent_games'  => $recent, // [{name, start_time}], newest first, last 72 h
            'shared_ips'    => $sharedList = array_values(array_slice(array_keys($ips), 0, 20)),
            'ip_gaps'       => $this->ipTimeGaps($sharedList, $memberIds, $pairGaps),
            // ip => [[nickA, nickB, hours|null], ...] - the gap per account pair
            'ip_gap_pairs'  => $this->namePairGaps($pairGaps, $meta),
            'min_ip_accounts' => $minAccts,
            'indirect_pairs' => $indirect, // [nickA, nickB, tables]: same table, linked only via the ring
            'vpn_pairs'     => $vpnPairs,  // [nickA, nickB, #VPN IPs]: linked only through VPN exits of one identity
            'pw_match'      => $pwMatch,
            'name_similar'  => $nameSim,
            'confidence'    => $this->confidence($pwMatch, $nameSim, $minAccts),
            'top_rank'      => $topRank,
            'score'         => $score,
        ];
    }

    /**
     * Ranked tables of the last $hours hours where >= 2 ring members sat,
     * with the table name, newest first (max 10).
     *
     * @return array<int,array{name:string,start_time:string}>
     */
    private function recentSharedGames(array $memberIds, int $hours): array
    {
        $in = implode(',', array_fill(0, count($memberIds), '?'));
        $parts = []; $bind = [];
        foreach ($this->ghpTables as $tbl) {
            $gameTbl = str_replace('_game_has_player`', '_game`', $tbl);
            if ($gameTbl === 'game_has_player') $gameTbl = 'game';
            $parts[] = "SELECT h.game_idgame, h.player_idplayer, h.start_time, g.name
                          FROM $tbl h LEFT JOIN $gameTbl g ON g.idgame = h.game_idgame
                         WHERE h.player_idplayer IN ($in) AND h.start_time >= (NOW() - INTERVAL ? HOUR)";
            $bind = array_merge($bind, $memberIds, [$hours]);
        }
        $out = [];
        foreach (DB::select(
            "SELECT game_idgame, MAX(name) AS name, MIN(start_time) AS start_time
               FROM (" . implode(' UNION ALL ', $parts) . ") u
              GROUP BY game_idgame HAVING COUNT(DISTINCT player_idplayer) >= 2
              ORDER BY start_time DESC LIMIT 10",
            $bind
        ) as $r) {
            $out[] = ['name' => (string) ($r->name ?? ('#' . $r->game_idgame)), 'start_time' => (string) $r->start_time];
        }
        return $out;
    }

    /**
     * For each shared IP: the smallest time gap in hours between sessions of
     * two DIFFERENT accounts on it (0 = online at the same time). A large gap
     * fits an address the provider handed out again (mobile CGNAT, dynamic
     * DSL) rather than one person - a hint for the admin, not a filter.
     * null = not determinable (session log only since Aug 2026).
     *
     * @return array<string,?int>
     */
    protected function ipTimeGaps(array $ips, array $playerIds, ?array &$pairGaps = null): array
    {
        $pairGaps = [];
        $out = array_fill_keys($ips, null);
        $playerIds = array_values(array_filter(array_map('intval', $playerIds)));
        if (!$ips || count($playerIds) < 2) return $out;

        $ipPh = implode(',', array_fill(0, count($ips), 'INET6_ATON(?)'));
        $pPh  = implode(',', array_fill(0, count($playerIds), '?'));
        $iv = []; // ip => player => [[from, to], ...]
        foreach (DB::select(
            "SELECT INET6_NTOA(ip) AS ip, player_id, connected_at, disconnected_at FROM server_session
              WHERE ip IN ($ipPh) AND player_id IN ($pPh)",
            array_merge($ips, $playerIds)
        ) as $r) {
            $from = (int) strtotime((string) $r->connected_at);
            $to   = $r->disconnected_at !== null ? (int) strtotime((string) $r->disconnected_at) : $from;
            $iv[$r->ip][(int) $r->player_id][] = [$from, $to];
        }
        // Per account pair: one IP shared by A+B at the same time and by
        // A+C weeks apart must not show as "same time" for A+C (Fall
        // 179.43.189.85: Sleepy/0ffense 0 h masked patcher 17 h).
        foreach ($iv as $ip => $byPlayer) {
            if (count($byPlayer) < 2) continue;
            $min = null;
            $players = array_keys($byPlayer);
            sort($players);
            for ($i = 0; $i < count($players); $i++) {
                for ($j = $i + 1; $j < count($players); $j++) {
                    $pmin = null;
                    foreach ($byPlayer[$players[$i]] as [$a0, $a1]) {
                        foreach ($byPlayer[$players[$j]] as [$b0, $b1]) {
                            $gap = max(0, max($a0, $b0) - min($a1, $b1));
                            $pmin = $pmin === null ? $gap : min($pmin, $gap);
                            if ($pmin === 0) break 2;
                        }
                    }
                    $pairGaps[$ip][] = [$players[$i], $players[$j], (int) round($pmin / 3600)];
                    $min = $min === null ? $pmin : min($min, $pmin);
                }
            }
            $out[$ip] = $min === null ? null : (int) round($min / 3600);
        }
        return $out;
    }

    /** ipTimeGaps' $pairGaps with nicknames instead of ids, at most 10 pairs per IP. */
    protected function namePairGaps(array $pairGaps, array $meta): array
    {
        $out = [];
        foreach ($pairGaps as $ip => $pairs) {
            usort($pairs, fn ($x, $y) => $x[2] <=> $y[2]);
            foreach (array_slice($pairs, 0, 10) as [$a, $b, $h]) {
                $out[$ip][] = [$meta[$a]->nickname ?? (string) $a, $meta[$b]->nickname ?? (string) $b, $h];
            }
        }
        return $out;
    }

    /**
     * Account pairs that used one weak IP within WEAK_IP_CONCURRENT_HOURS
     * of each other (session times; last_ip alone has none).
     *
     * @return array<string,true> "ip|a|b" with a < b
     */
    protected function weakConcurrentPairs(array $ipByPlayer): array
    {
        if (!$this->weakIps) return [];
        $users = [];
        foreach ($ipByPlayer as $pid => $set) {
            foreach ($set as $ip => $_) if (isset($this->weakIps[$ip])) $users[$ip][] = $pid;
        }
        $ips = array_keys(array_filter($users, fn ($u) => count($u) >= 2));
        $out = [];
        foreach (array_chunk($ips, 200) as $chunk) {
            $pairs = [];
            $this->ipTimeGaps($chunk, array_values(array_unique(array_merge(...array_map(fn ($ip) => $users[$ip], $chunk)))), $pairs);
            foreach ($pairs as $ip => $list) {
                foreach ($list as [$a, $b, $h]) {
                    if ($h <= self::WEAK_IP_CONCURRENT_HOURS) $out["$ip|" . min($a, $b) . '|' . max($a, $b)] = true;
                }
            }
        }
        return $out;
    }

    /**
     * Shared candidate IPs (>= 2 of the given accounts, <= $ipMax accounts
     * globally) that ipapi.is classifies as VPN/proxy/Tor/relay.
     * Unknown IPs (no key, day budget used up) stay "strong" - same as
     * before the classification existed.
     *
     * @return array<string,true>
     */
    protected function classifyWeakIps(array $ipByPlayer, array $ipAccounts, int $ipMax): array
    {
        $svc = app(IpReputationService::class);
        if (!$svc->enabled()) return [];
        $seen = [];
        foreach ($ipByPlayer as $set) {
            foreach ($set as $ip => $_) $seen[$ip] = ($seen[$ip] ?? 0) + 1;
        }
        $cand = [];
        foreach ($seen as $ip => $n) {
            if ($n >= 2 && ($ipAccounts[$ip] ?? PHP_INT_MAX) <= $ipMax) $cand[] = (string) $ip;
        }
        $weak = [];
        foreach ($svc->lookupMany($cand) as $ip => $info) {
            if ($info !== null && in_array($info['kind'] ?? '', self::WEAK_IP_KINDS, true)) $weak[$ip] = true;
        }
        return $weak;
    }

    /** Number of ranked tables where >= 2 of the ring's members sat. */
    private function ringSharedTables(array $memberIds, ?int $days, array $botIds): int
    {
        $in = implode(',', array_fill(0, count($memberIds), '?'));
        $parts = []; $bind = [];
        foreach ($this->ghpTables as $tbl) {
            $sql = "SELECT game_idgame, player_idplayer FROM $tbl WHERE player_idplayer IN ($in)";
            $bind = array_merge($bind, $memberIds);
            if ($days !== null) { $sql .= ' AND start_time >= (NOW() - INTERVAL ? DAY)'; $bind[] = $days; }
            $parts[] = $sql;
        }

        $row = DB::selectOne(
            "SELECT COUNT(*) AS c FROM (
                SELECT game_idgame FROM (" . implode(' UNION ALL ', $parts) . ") u
                 GROUP BY game_idgame HAVING COUNT(DISTINCT player_idplayer) >= 2
             ) t",
            $bind
        );
        return (int) ($row->c ?? 0);
    }

    private function confidence(bool $pwMatch, bool $nameSim, ?int $minAccts): string
    {
        if ($pwMatch || $nameSim || ($minAccts !== null && $minAccts <= 3)) return 'high';
        if ($minAccts !== null && $minAccts <= 6) return 'medium';
        return 'review';
    }

    /**
     * player_id => identity root: union over rare shared IPs
     * (<= IDENTITY_MAX_ACCOUNTS accounts) and identical passwords.
     *
     * @return array<int,int>
     */
    protected function identityRoots(array $ids, array $ipByPlayer, array $ipAccounts, array $pwByPlayer): array
    {
        $links = [];
        $byIp = [];
        $byWeakIp = [];
        foreach ($ids as $id) {
            foreach ($ipByPlayer[$id] ?? [] as $ip => $_) {
                $n = $ipAccounts[$ip] ?? PHP_INT_MAX;
                if (isset($this->weakIps[$ip])) {
                    if ($n <= $this->weakIpMax) $byWeakIp[$ip][] = $id;
                } elseif ($n <= self::IDENTITY_MAX_ACCOUNTS) {
                    $byIp[$ip][] = $id;
                }
            }
        }
        $byPw = [];
        foreach ($ids as $id) {
            if (($pwByPlayer[$id] ?? null) !== null) $byPw[$pwByPlayer[$id]][] = $id;
        }
        foreach ([$byIp, $byPw] as $groups) {
            foreach ($groups as $g) {
                for ($i = 1, $n = count($g); $i < $n; $i++) $links[] = ['a' => $g[0], 'b' => $g[$i]];
            }
        }
        $roots = [];
        foreach ($this->components($links) as $comp) {
            $r = min($comp);
            foreach ($comp as $id) $roots[(int) $id] = $r;
        }
        if (!$byWeakIp) return $roots;

        // VPN exits: join two identities (strong clusters or single accounts)
        // only when they share >= MIN_WEAK_IPS DIFFERENT exits, or were on
        // one exit at the same time.
        $rootOf = fn ($id) => $roots[$id] ?? $id;
        $shared = []; // "rootA|rootB" => [ip => true]
        $concurrent = []; // "rootA|rootB" => true
        foreach ($byWeakIp as $ip => $g) {
            sort($g);
            for ($i = 0, $n = count($g); $i < $n; $i++) {
                for ($j = $i + 1; $j < $n; $j++) {
                    $ra = $rootOf($g[$i]); $rb = $rootOf($g[$j]);
                    if ($ra === $rb) continue;
                    $key = min($ra, $rb) . '|' . max($ra, $rb);
                    $shared[$key][$ip] = true;
                    if (isset($this->weakConcurrent["$ip|{$g[$i]}|{$g[$j]}"])) $concurrent[$key] = true;
                }
            }
        }
        $links = [];
        foreach ($roots as $id => $r) $links[] = ['a' => $id, 'b' => $r];
        foreach ($shared as $key => $set) {
            if (count($set) < self::MIN_WEAK_IPS && !isset($concurrent[$key])) continue;
            [$a, $b] = explode('|', $key);
            $links[] = ['a' => (int) $a, 'b' => (int) $b];
        }
        $roots = [];
        foreach ($this->components($links) as $comp) {
            $r = min($comp);
            foreach ($comp as $id) $roots[(int) $id] = $r;
        }
        return $roots;
    }

    /** Union-find over the edges -> list of member id lists. */
    protected function components(array $edges): array
    {
        $parent = [];
        $find = function ($x) use (&$parent, &$find) {
            while (($parent[$x] ?? $x) !== $x) {
                $parent[$x] = $parent[$parent[$x] ?? $x] ?? $parent[$x];
                $x = $parent[$x];
            }
            return $x;
        };
        $union = function ($a, $b) use (&$parent, $find) {
            $ra = $find($a); $rb = $find($b);
            if ($ra !== $rb) $parent[$ra] = $rb;
        };
        foreach ($edges as $e) {
            $parent[$e['a']] = $parent[$e['a']] ?? $e['a'];
            $parent[$e['b']] = $parent[$e['b']] ?? $e['b'];
            $union($e['a'], $e['b']);
        }
        $groups = [];
        foreach ($parent as $node => $_) $groups[$find($node)][] = $node;
        return array_values($groups);
    }

    protected function nameSimilar(string $a, string $b): bool
    {
        $a = mb_strtolower(trim($a)); $b = mb_strtolower(trim($b));
        if ($a === '' || $b === '') return false;
        if ($a === $b) return true;
        if (mb_strlen($a) >= 3 && mb_strlen($b) >= 3 && (str_contains($a, $b) || str_contains($b, $a))) return true;
        return levenshtein($a, $b) <= 2;
    }

    protected function usableIp(?string $ip): bool
    {
        if ($ip === null || $ip === '') return false;
        if (in_array($ip, array_merge(GameServerAttackDetector::proxyIps(), self::LOOPBACK_IPS), true)) return false;
        return (bool) filter_var($ip, FILTER_VALIDATE_IP);
    }

    private function resolvePlayer($player): ?int
    {
        if ($player === null || $player === '') return null;
        if (is_int($player) || ctype_digit((string) $player)) return (int) $player;
        $id = DB::table('player')->where('username', (string) $player)->value('player_id');
        if ($id === null) {
            // Self-deleted account: look it up by its original nick.
            $id = $this->deletedIdsByNick([(string) $player])[mb_strtolower((string) $player)] ?? null;
        }
        if ($id === null) {
            // Hard-deleted row: the nick still lives in the session log.
            $id = DB::table('server_session')->where('nick', (string) $player)
                ->whereNotNull('player_id')->orderByDesc('session_id')->value('player_id');
        }
        return $id !== null ? (int) $id : -1; // -1 = no match, yields an empty set
    }

    protected function aesKey(): ?string
    {
        $salt = (string) env('APP_SALT', '');
        if ($salt === '') return null;
        $key = str_repeat("\0", 16);
        for ($i = 0, $n = strlen($salt); $i < $n; $i++) {
            $key[$i % 16] = chr(ord($key[$i % 16]) ^ ord($salt[$i]));
        }
        return $key;
    }

    /**
     * Self-deleted accounts keep their player row (username becomes
     * deleted_<id>, active = 0), so games, sessions, IPs and password stay.
     * The original nick only survives in suspended_nicknames (live table +
     * season snapshots in pokerth_seasons).
     *
     * @return array<int,string> player_id => original nickname, for every id in
     *   $ids whose username in $meta is deleted_<id> (nick may be unknown: '')
     */
    protected function deletedNicks(array $ids, array $meta): array
    {
        $deleted = [];
        foreach ($ids as $id) {
            $u = $meta[$id]->username ?? null;
            if ($u !== null && $u === 'deleted_' . $id) $deleted[(int) $id] = '';
        }
        if (!$deleted) return [];

        foreach ($this->suspendedNicknameTables() as $tbl) {
            try {
                foreach (array_chunk(array_keys($deleted), 500) as $chunk) {
                    foreach (DB::table($tbl)->whereIn('player_id', $chunk)->orderBy('id')
                        ->get(['player_id', 'nickname']) as $r) {
                        // Live table is read last, so its entry wins.
                        if ((string) $r->nickname !== '') $deleted[(int) $r->player_id] = (string) $r->nickname;
                    }
                }
            } catch (\Throwable $e) {
                // Snapshot without player_id column / no grant: skip.
            }
        }

        // Still unknown (e.g. hard-deleted row): last nick seen in a session.
        $unknown = array_keys(array_filter($deleted, fn ($n) => $n === ''));
        if ($unknown) {
            $ph = implode(',', array_fill(0, count($unknown), '?'));
            foreach (DB::select(
                "SELECT s.player_id, s.nick FROM server_session s
                   JOIN (SELECT player_id, MAX(session_id) AS sid FROM server_session
                          WHERE player_id IN ($ph) AND nick IS NOT NULL AND nick <> ''
                            AND nick NOT LIKE 'deleted\\_%' GROUP BY player_id) m ON m.sid = s.session_id",
                $unknown
            ) as $r) {
                $deleted[(int) $r->player_id] = (string) $r->nick;
            }
        }
        return $deleted;
    }

    /**
     * Original nick => player_id of a self-deleted account (username
     * deleted_<id>), case-insensitive keys. Used where accounts are linked by
     * nickname (BBC), which breaks once the username was rewritten.
     *
     * @param string[] $nicks
     * @return array<string,int>
     */
    protected function deletedIdsByNick(array $nicks): array
    {
        $nicks = array_values(array_unique(array_filter(array_map('strval', $nicks))));
        if (!$nicks) return [];

        $cand = []; // lower nick => [player_id => true]
        foreach ($this->suspendedNicknameTables() as $tbl) {
            try {
                foreach (array_chunk($nicks, 500) as $chunk) {
                    foreach (DB::table($tbl)->whereIn('nickname', $chunk)->whereNotNull('player_id')
                        ->get(['player_id', 'nickname']) as $r) {
                        $cand[mb_strtolower((string) $r->nickname)][(int) $r->player_id] = true;
                    }
                }
            } catch (\Throwable $e) {
                // see deletedNicks()
            }
        }
        if (!$cand) return [];

        $allIds = [];
        foreach ($cand as $set) $allIds += $set;
        $isDeleted = [];
        foreach (array_chunk(array_keys($allIds), 500) as $chunk) {
            foreach (DB::table('player')->whereIn('player_id', $chunk)->where('username', 'LIKE', 'deleted\_%')
                ->get(['player_id', 'username']) as $r) {
                if ($r->username === 'deleted_' . $r->player_id) $isDeleted[(int) $r->player_id] = true;
            }
        }

        $out = [];
        foreach ($cand as $nick => $set) {
            $ids = array_keys(array_intersect_key($set, $isDeleted));
            if ($ids) $out[$nick] = max($ids); // nick reused after deletion: newest account
        }
        return $out;
    }

    /**
     * Was the account banned when it was deleted? Deletion overwrites active,
     * so the last ban/unban in the admin audit log decides.
     *
     * @return array<int,bool> player_id => banned
     */
    protected function bannedBeforeDeletion(array $ids): array
    {
        if (!$ids) return [];
        $out = [];
        try {
            foreach (DB::table('admin_action')->whereIn('target_player_id', $ids)
                ->whereIn('action', ['ban', 'unban'])->where('success', 1)
                ->orderBy('id')->get(['target_player_id', 'action']) as $r) {
                $out[(int) $r->target_player_id] = $r->action === 'ban';
            }
        } catch (\Throwable $e) {
            // audit table missing: unknown = not banned
        }
        return $out;
    }

    /** suspended_nicknames tables: season snapshots first, live table last. */
    private function suspendedNicknameTables(): array
    {
        static $tables = null;
        if ($tables !== null) return $tables;
        $tables = [];
        try {
            foreach (DB::select(
                "SELECT TABLE_NAME AS t FROM information_schema.TABLES
                  WHERE TABLE_SCHEMA = 'pokerth_seasons' AND TABLE_NAME LIKE '%suspended_nicknames'
                  ORDER BY TABLE_NAME"
            ) as $r) {
                $tables[] = 'pokerth_seasons.' . $r->t;
            }
        } catch (\Throwable $e) {
            // no access to the seasons schema
        }
        $tables[] = 'suspended_nicknames';
        return $tables;
    }

    /** @return int[] */
    protected function botIds(): array
    {
        $nicks = array_values(array_unique(array_filter(
            array_merge([(string) config('services.game_server_admin.nick')], self::BOT_NICKS)
        )));
        if (!$nicks) return [0];
        $ids = DB::table('player')->whereIn('username', $nicks)->pluck('player_id')->map(fn ($v) => (int) $v)->all();
        return $ids ?: [0];
    }

    private function params(?int $days, int $minTables, int $ipMaxAccounts, ?int $focusId): array
    {
        return compact('days', 'minTables', 'ipMaxAccounts', 'focusId');
    }
}
