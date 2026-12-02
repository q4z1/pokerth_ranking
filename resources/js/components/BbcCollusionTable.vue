<template>
    <admin-panel
        title="Collusion / multi-seat (BBC)"
        :subtitle="subtitle"
        :count="rings.length"
        :loading="loading"
        @refresh="load"
    >
        <template #toolbar>
            <el-tooltip content="Time window of the shared BBC tables" placement="top">
                <el-select v-model="since" class="collusion-filter" @change="load">
                    <el-option label="Since 2026" value="all" />
                    <el-option label="Last 48 hours" value="48h" />
                    <el-option label="Last week" value="week" />
                    <el-option label="Last month" value="month" />
                    <el-option label="Last year" value="year" />
                </el-select>
            </el-tooltip>
            <el-tooltip content="Minimum confidence" placement="top">
                <el-select v-model="confidence" class="collusion-filter" @change="load">
                    <el-option label="Any confidence" value="" />
                    <el-option label="Medium and up" value="medium" />
                    <el-option label="High only" value="high" />
                </el-select>
            </el-tooltip>
            <el-tooltip content="Minimum shared BBC tables per pair" placement="top">
                <el-input-number v-model="minTables" :min="1" :max="100" controls-position="right" @change="load" />
            </el-tooltip>
            <el-tooltip content="An IP / fingerprint counts only if used by at most this many nicks" placement="top">
                <el-input-number v-model="ipMax" :min="2" :max="12" controls-position="right" @change="load" />
            </el-tooltip>
            <el-tooltip content="Both nicks must have used the IP / fingerprint within this many days" placement="top">
                <el-input-number v-model="windowDays" :min="0" :max="365" controls-position="right" @change="load" />
            </el-tooltip>
            <el-tooltip content="Let a shared registration IP / fingerprint form a ring on its own (weak: registering others is allowed)" placement="top">
                <el-switch v-model="withRegs" active-text="Registration links" @change="load" />
            </el-tooltip>
        </template>

        <div v-loading="loading" class="collusion-list">
            <p class="admin-muted collusion-note">
                Only data since 2026 (older is historical and reviewed). BBC players are linked to PokerTH accounts by nickname. Strong signals: both nicks posted in the
                shoutbox from the same IP / browser fingerprint, shared PokerTH IP (used within the time window), same
                password, and "same table from shared IP": at a shared BBC table one nick was connected from the
                other's IP (PokerTH sessions, logged since Aug 2026). A shared
                registration IP / fingerprint is only weak evidence, because registering other players is allowed.
                Staff shoutbox traces are excluded.
            </p>

            <p v-if="!loading && !rings.length" class="admin-muted collusion-empty">
                {{ error || 'No suspicious rings for these filters.' }}
            </p>

            <p v-else-if="rings.length < total" class="admin-muted collusion-note">
                Showing top {{ rings.length }} of {{ total }} rings.
            </p>

            <el-card v-for="(ring, i) in rings" :key="i" shadow="never" class="collusion-ring">
                <template #header>
                    <div class="collusion-ring__head">
                        <span class="collusion-ring__idx">#{{ i + 1 }}</span>
                        <el-tooltip v-if="onlyAnonymousIps(ring.shared_ips, ipInfo)" content="All shared IPs are VPN / proxy / Tor / hosting – weak IP evidence" placement="top">
                            <el-tag type="danger" effect="plain" round disable-transitions>
                                VPN-only IPs
                            </el-tag>
                        </el-tooltip>
                        <el-tooltip v-if="onlyTimeSeparatedIps(ring.shared_ips, ring.ip_gaps)" content="Every shared IP was used by the accounts only more than 24 h apart – may be provider address reuse (mobile/dynamic) instead of one person. Weigh it yourself." placement="top">
                            <el-tag type="warning" effect="plain" round disable-transitions>
                                IPs only time-separated
                            </el-tag>
                        </el-tooltip>
                        <el-tag :type="confidenceType(ring.confidence)" disable-transitions>
                            {{ ring.confidence }}
                        </el-tag>
                        <el-tooltip content="Games where two ring members finished 1st and 2nd (ticket places)" placement="top">
                            <el-tag v-if="ring.top2_together" type="warning" effect="dark" round disable-transitions>
                                {{ ring.top2_together }}× top-2 together
                            </el-tag>
                        </el-tooltip>
                        <span class="collusion-ring__meta">
                            {{ ring.size }} nicks · {{ ring.shared_tables }} shared BBC tables
                        </span>
                        <span class="collusion-ring__seen">last together: {{ formatDateTime(ring.last_seen) }}</span>
                    </div>
                </template>

                <el-table class="admin-table" :data="ring.members" row-key="bbc_id" stripe :row-class-name="rowClass">
                    <el-table-column label="Player" min-width="190">
                        <template #default="{ row }">
                            <player-ref v-if="row.player_id" :player="row" />
                            <span v-else class="player-ref">
                                {{ row.nickname }}
                                <el-tag size="small" type="info" disable-transitions>no PokerTH account</el-tag>
                            </span>
                            <el-tooltip
                                v-if="row.pw_group"
                                :content="'Shares password group ' + row.pw_group + ' with other members'"
                                placement="top"
                            >
                                <el-tag size="small" type="danger" effect="plain" class="collusion-pw" disable-transitions>
                                    pw {{ row.pw_group }}
                                </el-tag>
                            </el-tooltip>
                        </template>
                    </el-table-column>
                    <el-table-column label="BBC games" width="100" align="right" prop="games" />
                    <el-table-column label="Wins" width="70" align="right" prop="wins" />
                    <el-table-column label="Top 2" width="70" align="right" prop="top2" />
                    <el-table-column label="Shouts" width="80" align="right" prop="shouts" />
                    <el-table-column label="Shout IPs / FPs" width="130" align="right">
                        <template #default="{ row }">{{ row.bbc_ips }} / {{ row.fps }}</template>
                    </el-table-column>
                    <el-table-column label="Last login" width="120">
                        <template #default="{ row }">{{ row.last_login ? row.last_login.slice(0, 10) : '—' }}</template>
                    </el-table-column>
                    <el-table-column label="Action" width="110" align="right">
                        <template #default="{ row }">
                            <template v-if="row.player_id">
                                <span v-if="row.deleted" class="admin-muted">account deleted</span>
                                <el-button v-else-if="!row.banned" size="small" type="danger" @click="ban(row)">Ban</el-button>
                                <el-button v-else size="small" type="success" plain @click="unban(row)">Unban</el-button>
                            </template>
                        </template>
                    </el-table-column>
                </el-table>

                <ul class="collusion-ring__links">
                    <li v-for="(l, j) in ring.links" :key="j" :class="{ 'is-weak': l.weak_only }">
                        <strong>{{ l.a }}</strong> — <strong>{{ l.b }}</strong>
                        ({{ l.tables }} tables): {{ l.via.join(', ') }}
                    </li>
                </ul>

                <p v-if="ring.shout_aliases && ring.shout_aliases.length" class="collusion-ring__aliases">
                    shoutbox aliases:
                    <el-tooltip
                        v-for="a in ring.shout_aliases"
                        :key="a.nickname"
                        :content="a.shouts + ' shout(s), same IP/fingerprint as ' + a.linked_to"
                        placement="top"
                    >
                        <el-tag size="small" effect="plain" class="collusion-alias" disable-transitions>
                            {{ a.nickname }}
                        </el-tag>
                    </el-tooltip>
                </p>

                <shared-ips :ips="ring.shared_ips" :info="ipInfo" :enabled="ipInfoEnabled" :gaps="ring.ip_gaps || {}" />
            </el-card>
        </div>
    </admin-panel>
</template>

<script>
import AdminPanel from './AdminPanel.vue'
import PlayerRef from './PlayerRef.vue'
import SharedIps, { onlyAnonymousIps, onlyTimeSeparatedIps } from './SharedIps.vue'
import { apiGet, apiPost, confirmAction, formatDateTime, notice, reportError } from '../admin/adminUtils.js'

const SINCE_DAYS = { '48h': 2, week: 7, month: 30, year: 365 }

export default {
    name: 'BbcCollusionTable',
    components: { AdminPanel, PlayerRef, SharedIps },
    data() {
        return {
            rings: [],
            total: 0,
            ipInfo: {},
            ipInfoEnabled: false,
            loading: false,
            error: '',
            since: 'month',
            confidence: '',
            minTables: 2,
            ipMax: 3,
            windowDays: 7,
            withRegs: false,
        }
    },
    computed: {
        subtitle() {
            const open = this.rings.reduce(
                (n, r) => n + r.members.filter((m) => m.player_id && !m.banned && !m.deleted).length,
                0
            )
            return this.rings.length ? `${open} member(s) not banned yet` : ''
        },
    },
    mounted() {
        this.load()
    },
    methods: {
        formatDateTime,
        onlyAnonymousIps,
        onlyTimeSeparatedIps,
        confidenceType(c) {
            return { high: 'danger', medium: 'warning', review: 'info' }[c] || 'info'
        },
        rowClass({ row }) {
            return row.banned || row.deleted ? 'is-banned' : ''
        },
        async load() {
            this.loading = true
            this.error = ''
            try {
                const params = {
                    min_tables: this.minTables,
                    ip_max_accounts: this.ipMax,
                    window_days: this.windowDays,
                    include_registrations: this.withRegs ? 1 : 0,
                    limit: 200,
                }
                if (this.since !== 'all') params.days = SINCE_DAYS[this.since]
                if (this.confidence) params.confidence = this.confidence
                const data = await apiGet('/reports/collusion-bbc', params)
                this.rings = data.success ? data.rings : []
                this.total = data.success ? data.total : 0
                this.ipInfo = (data.success && data.ip_info) || {}
                this.ipInfoEnabled = !!(data.success && data.ip_info_enabled)
                if (!data.success) this.error = data.msg || 'Could not load BBC collusion rings.'
            } catch (err) {
                reportError(err, 'Could not load BBC collusion rings.')
            } finally {
                this.loading = false
            }
        },
        async ban(row) {
            try {
                await confirmAction(
                    `Ban "${row.username}"? This nick shares BBC tables and an IP/fingerprint/password link with the ring.`,
                    'Ban player',
                    { confirmButtonText: 'Ban player', confirmButtonClass: 'el-button--danger' }
                )
            } catch {
                return
            }
            try {
                const data = await apiPost(`/banlist/${row.player_id}`, { action: 'ban', resolve_reports: 1 })
                if (!data.success) return notice(data.msg || 'Ban failed.', 'error')
                notice(`${row.username} banned.`)
                this.load()
            } catch (err) {
                reportError(err, 'Ban failed.')
            }
        },
        async unban(row) {
            try {
                const data = await apiPost(`/banlist/${row.player_id}`, { action: 'unban' })
                if (!data.success) return notice(data.msg || 'Unban failed.', 'error')
                notice(`${row.username} unbanned.`)
                this.load()
            } catch (err) {
                reportError(err, 'Unban failed.')
            }
        },
    },
}
</script>

<style scoped>
.collusion-list {
    display: flex;
    flex-direction: column;
    gap: 16px;
}
.collusion-ring__head {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 8px 12px;
}
.collusion-ring__idx,
.collusion-ring__meta {
    font-weight: 700;
}
.collusion-ring__seen {
    color: var(--el-text-color-secondary);
    font-size: 0.85em;
}
.collusion-ring__links {
    margin: 10px 0 0;
    padding-left: 18px;
    font-size: 0.85em;
}
.collusion-ring__links .is-weak {
    color: var(--el-text-color-secondary);
}
.collusion-ring__aliases {
    margin: 8px 0 0;
    font-size: 0.85em;
    display: flex;
    flex-wrap: wrap;
    gap: 4px;
    align-items: center;
}
.collusion-filter {
    width: 150px;
}
.collusion-pw {
    margin-left: 6px;
}
.collusion-note,
.collusion-empty {
    margin: 0 0 4px;
}
</style>
