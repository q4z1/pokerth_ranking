<template>
    <admin-panel
        :title="mode === 'online' ? 'Online now' : 'Players'"
        :subtitle="subtitle"
        :count="mode === 'online' ? filteredRows.length : total"
        :loading="loading"
        :total="mode === 'online' ? filteredRows.length : total"
        :page="page"
        :page-size="pageSize"
        @refresh="load"
        @update:page="onPage"
        @update:pageSize="onPageSize"
    >
        <template #toolbar>
            <el-radio-group v-model="mode" @change="onModeChange">
                <el-radio-button value="accounts">Accounts</el-radio-button>
                <el-radio-button value="online">Online now{{ onlineTotal !== null ? ` (${onlineTotal})` : '' }}</el-radio-button>
            </el-radio-group>
            <template v-if="mode === 'accounts'">
                <el-input
                    v-model="filters.q"
                    class="admin-toolbar__search"
                    placeholder="Nickname or ID"
                    :prefix-icon="Search"
                    clearable
                    @input="debouncedReload"
                />
                <el-input
                    v-model="filters.ip"
                    class="admin-toolbar__search player-admin__ip-input"
                    placeholder="IP, prefix or a.b.c.d/nn"
                    clearable
                    @input="debouncedReload"
                />
                <ip-type-tag
                    v-if="clickedIp && clickedIp === filters.ip"
                    :entry="clickedIpType"
                    :checking="checkingIp === clickedIp"
                    checkable
                    @check="checkIp(clickedIp)"
                />
                <el-select v-model="filters.ip_scope" class="admin-toolbar__select player-admin__narrow" @change="reload">
                    <el-option label="Last IP" value="last" />
                    <el-option label="Any IP used" value="any" />
                </el-select>
                <el-select v-model="filters.status" class="admin-toolbar__select player-admin__narrow" @change="reload">
                    <el-option label="All" value="all" />
                    <el-option label="Not banned" value="active" />
                    <el-option label="Banned" value="banned" />
                    <el-option label="Suspects" value="suspect" />
                </el-select>
                <el-checkbox v-model="filters.online" label="Online only" @change="reload" />
            </template>
            <el-input
                v-else
                v-model="search"
                class="admin-toolbar__search"
                placeholder="Filter nickname or IP"
                :prefix-icon="Search"
                clearable
            />
        </template>

        <!-- Accounts (serverseitig gefiltert/sortiert/geblättert) -->
        <el-table
            v-if="mode === 'accounts'"
            v-loading="loading"
            class="admin-table"
            :data="rows"
            row-key="player_id"
            stripe
            :row-class-name="rowClass"
            :empty-text="loading ? 'Loading…' : 'No players found.'"
            :default-sort="{ prop: sort, order: dir === 'asc' ? 'ascending' : 'descending' }"
            @sort-change="onServerSort"
        >
            <el-table-column prop="online" label="" width="44" align="center" sortable="custom">
                <template #default="{ row }">
                    <el-tooltip v-if="row.online" :content="'Online since ' + formatDateTime(row.online_since)" placement="top">
                        <span class="player-admin__dot is-online" />
                    </el-tooltip>
                    <span v-else class="player-admin__dot" />
                </template>
            </el-table-column>
            <el-table-column prop="player_id" label="ID" width="90" sortable="custom" />
            <el-table-column prop="username" label="Nickname" min-width="170" sortable="custom">
                <template #default="{ row }">
                    <el-link type="primary" :underline="false" @click="openDetail(row)">{{ row.username }}</el-link>
                    <el-tag v-if="row.banned" size="small" type="danger" disable-transitions>banned</el-tag>
                    <el-tag v-if="row.muted" size="small" type="warning" effect="plain" disable-transitions>muted</el-tag>
                    <suspect-tag :suspect="row.suspect" @open="openDetail" />
                </template>
            </el-table-column>
            <el-table-column prop="last_login" label="Last login" width="150" sortable="custom">
                <template #default="{ row }">{{ formatDateTime(row.last_login) }}</template>
            </el-table-column>
            <el-table-column prop="last_ip" label="Last IP" min-width="150" sortable="custom">
                <template #default="{ row }">
                    <ip-cell :ip="row.online ? row.online_ip || row.last_ip : row.last_ip" @filter="filterByIp" />
                </template>
            </el-table-column>
            <el-table-column label="Location" min-width="200">
                <template #default="{ row }">
                    <geo-cell :geo="row.online ? row.online_geo || row.geo : row.geo" />
                </template>
            </el-table-column>
            <el-table-column label="IP shared" width="100" align="right">
                <template #default="{ row }">
                    <shared-cell
                        :count="row.ip_accounts"
                        :ip="row.online ? row.online_ip || row.last_ip : row.last_ip"
                        @show="showIpNicks"
                    />
                </template>
            </el-table-column>
            <el-table-column label="Reports" width="90" align="right">
                <template #default="{ row }">
                    <reports-cell
                        :total="row.total_reports"
                        :counts="row.reports"
                        :recent="row.recent_reports"
                        @show="showReports(row)"
                    />
                </template>
            </el-table-column>
            <el-table-column prop="created" label="Registered" width="110" sortable="custom">
                <template #default="{ row }">{{ formatDate(row.created) }}</template>
            </el-table-column>
            <el-table-column label="Action" width="290" align="right">
                <template #default="{ row }">
                    <el-tooltip :content="row.online ? 'Private message from your game account' : 'Player is offline – delivered at the next login'" placement="top">
                        <span>
                            <el-button size="small" @click="askMessage(row)">Message</el-button>
                        </span>
                    </el-tooltip>
                    <el-tooltip
                        :content="row.online ? 'Kick, 24 h IP ban and account ban – live on the game server' : 'Player is not online'"
                        placement="top"
                    >
                        <span>
                            <el-button size="small" type="danger" :disabled="!row.online" @click="askKickban(row)">Kickban</el-button>
                        </span>
                    </el-tooltip>
                    <el-button v-if="row.banned" size="small" type="success" plain @click="setBan(row, false)">Unban</el-button>
                    <el-button v-else size="small" type="danger" plain @click="setBan(row, true)">Ban</el-button>
                </template>
            </el-table-column>
        </el-table>

        <!-- Online now (inkl. Gäste) -->
        <el-table
            v-else
            v-loading="loading"
            class="admin-table"
            :data="pagedRows"
            row-key="session_id"
            stripe
            :empty-text="loading ? 'Loading…' : 'Nobody online.'"
            :default-sort="{ prop: 'online_since', order: 'descending' }"
            @sort-change="onSortChange"
        >
            <el-table-column prop="username" label="Nickname" min-width="170" sortable="custom">
                <template #default="{ row }">
                    <el-link v-if="row.player_id" type="primary" :underline="false" @click="openDetail(row)">
                        {{ row.username }}
                    </el-link>
                    <span v-else>{{ row.username }}</span>
                    <el-tag v-if="row.guest" size="small" type="info" disable-transitions>guest</el-tag>
                    <el-tag v-if="row.banned" size="small" type="danger" disable-transitions>banned</el-tag>
                    <el-tag v-if="row.muted" size="small" type="warning" effect="plain" disable-transitions>muted</el-tag>
                    <suspect-tag :suspect="row.suspect" @open="openDetail" />
                </template>
            </el-table-column>
            <el-table-column prop="online_since" label="Online since" width="150" sortable="custom">
                <template #default="{ row }">{{ formatDateTime(row.online_since) }}</template>
            </el-table-column>
            <el-table-column prop="ip" label="IP" min-width="150" sortable="custom">
                <template #default="{ row }">
                    <ip-cell :ip="row.ip" @filter="filterByIp" />
                </template>
            </el-table-column>
            <el-table-column label="Location" min-width="200">
                <template #default="{ row }"><geo-cell :geo="row.geo" /></template>
            </el-table-column>
            <el-table-column prop="ip_accounts" label="IP shared" width="100" align="right" sortable="custom">
                <template #default="{ row }">
                    <!-- Gäste zählen nicht mit; eine 0 ohne Accounts auf der IP ist nur Rauschen. -->
                    <shared-cell v-if="!row.guest || row.ip_accounts" :count="row.ip_accounts" :ip="row.ip" @show="showIpNicks" />
                    <!-- Leerer Slot würde el-table auf den prop-Rohwert (0) zurückfallen lassen. -->
                    <span v-else></span>
                </template>
            </el-table-column>
            <el-table-column label="Client" width="170">
                <template #default="{ row }">{{ clientLabel(row.build_id, row.platform) }}</template>
            </el-table-column>
            <el-table-column prop="table" label="Table" min-width="170" sortable="custom">
                <template #default="{ row }">
                    <span v-if="row.table" class="player-admin__table" :title="row.table_title">
                        <span class="player-admin__table-state" :class="{ 'is-running': row.table_running }" />
                        <span v-if="row.table_spectator" title="spectating">👁 </span>
                        <span class="player-admin__table-name">{{ row.table }}</span>
                        <el-tag
                            v-if="row.table_type"
                            class="player-admin__table-type"
                            size="small"
                            :type="row.table_type === 'ranking' ? 'primary' : 'info'"
                            disable-transitions
                        >{{ row.table_type === 'ranking' ? 'rank' : 'custom' }}</el-tag>
                    </span>
                    <span v-else-if="row.table_known" class="admin-muted">lobby</span>
                    <span v-else class="admin-muted" :title="lobbyError || 'Loading the lobby from the game server …'">{{ lobbyError ? '?' : '…' }}</span>
                </template>
            </el-table-column>
            <el-table-column label="Action" width="190" align="right">
                <template #default="{ row }">
                    <el-button size="small" @click="askMessage(row)">Message</el-button>
                    <el-button size="small" type="danger" @click="askKickban(row)">Kickban</el-button>
                </template>
            </el-table-column>
        </el-table>

        <p class="player-admin__note admin-muted">
            Online = open session in the current game-server run, refreshed every 30 s. Times are server time (Europe/Berlin).
            “IP shared” = distinct registered nicks on that IP in the last 14 days (guests not counted).
            “Suspect” = account younger than 30 days that shared an IP with a banned or muted account (within 14 days, IPs with
            more than 5 accounts ignored) or uses a blacklisted avatar – a hint, not proof.
            <template v-if="geoip">
                <a href="https://db-ip.com" target="_blank" rel="noopener">IP Geolocation by DB-IP</a>.
            </template>
            <template v-else>GeoIP database missing – run <code>php artisan geoip:update</code>.</template>
        </p>

        <!-- Private Nachricht vom Game-Account des Admins (Antworten kommen im eigenen Client an) -->
        <el-dialog v-model="pm.open" title="Private message" width="min(520px, 94vw)" append-to-body>
            <template v-if="pm.row">
                <p>
                    To <strong>{{ pm.row.username }}</strong>
                    <span v-if="pm.row.guest" class="admin-muted"> (guest)</span>,
                    sent as a private chat message from your game account.
                </p>
                <p v-if="pm.row.player_id && !pm.row.online && !pm.row.guest" class="admin-muted">
                    Not online right now – the game server holds the message until the next login (up to 30 days).
                </p>
                <el-input
                    v-model="pm.text"
                    type="textarea"
                    :autosize="{ minRows: 2, maxRows: 5 }"
                    placeholder="Message"
                    @keydown.enter.exact.prevent="doMessage"
                />
                <div class="player-admin__pm-meta admin-muted">
                    <span :class="{ 'player-admin__pm-over': pmBytes > PM_MAX_BYTES }">{{ pmBytes }} / {{ PM_MAX_BYTES }} bytes</span>
                    <span>Replies reach your account when you log in with your client (offline replies need the QML client).</span>
                </div>
                <p class="admin-muted player-admin__pm-hint">
                    A player at a running table gets the message after the game (servers before that feature reject it).
                    Disconnect your own client first: a second login under your name is refused (web client) or kicks it (desktop client).
                </p>
            </template>
            <template #footer>
                <el-button @click="pm.open = false">Cancel</el-button>
                <el-button
                    type="primary"
                    :loading="pm.busy"
                    :disabled="!pm.text.trim() || pmBytes > PM_MAX_BYTES"
                    @click="doMessage"
                >Send</el-button>
            </template>
        </el-dialog>

        <!-- Kickban-Bestätigung -->
        <el-dialog v-model="kick.open" title="Kickban player" width="min(520px, 94vw)" append-to-body>
            <template v-if="kick.row">
                <p>
                    <strong>{{ kick.row.username }}</strong>
                    <span v-if="kick.row.guest" class="admin-muted"> (guest)</span>
                    will be kicked from the game server right now. The server also bans the IP for 24 h
                    <template v-if="!kick.row.guest">and sets the account to banned</template>.
                </p>
                <p>
                    IP <code>{{ kickIp || '—' }}</code>
                    <geo-cell :geo="kickGeo" class="player-admin__inline-geo" />
                </p>
                <el-alert
                    v-if="kick.row.ip_accounts > 1"
                    type="warning"
                    :closable="false"
                    show-icon
                    :title="`${kick.row.ip_accounts} different registered nicks used this IP in the last 14 days – the 24 h IP ban hits all of them (shared IP / CGNAT / VPN?).`"
                >
                    <el-link type="primary" :underline="false" @click="showIpNicks(kickIp)">Show the nicks</el-link>
                </el-alert>
                <ban-reason-select v-model="kick.reason" />
                <p class="admin-muted">
                    {{ kick.row.guest ? 'Guests have no email address – the reason is only logged.' : 'The player receives an email with this reason.' }}
                </p>
                <el-checkbox v-if="kick.row.player_id" v-model="kick.resolveReports" label="Close open reports against this player" />
            </template>
            <template #footer>
                <el-button @click="kick.open = false">Cancel</el-button>
                <el-button type="danger" :loading="kick.busy" :disabled="!kick.reason" @click="doKickban">Kickban now</el-button>
            </template>
        </el-dialog>

        <!-- Nicks auf einer IP -->
        <el-dialog v-model="ipNicks.open" width="min(760px, 96vw)" append-to-body>
            <template #header>
                Nicks on <code>{{ ipNicks.ip }}</code>
                <geo-cell :geo="ipNicks.geo" class="player-admin__inline-geo" />
                <ip-type-tag v-if="!ipNicks.loading" :entry="ipNicks.ipType" />
            </template>
            <el-table
                v-loading="ipNicks.loading"
                :data="ipNicks.list"
                size="small"
                class="admin-table"
                max-height="60vh"
                :row-class-name="({ row }) => (row.banned ? 'is-banned' : row.recent ? '' : 'player-admin__old')"
                empty-text="No sessions recorded for this IP."
            >
                <el-table-column label="Nickname" min-width="170">
                    <template #default="{ row }">
                        <span v-if="row.online" class="player-admin__dot is-online" title="online" />
                        <el-link v-if="row.player_id" type="primary" :underline="false" @click="openDetail(row)">{{ row.nick }}</el-link>
                        <span v-else>{{ row.nick }}</span>
                        <el-tag v-if="row.banned" size="small" type="danger" disable-transitions>banned</el-tag>
                    </template>
                </el-table-column>
                <el-table-column prop="sessions" label="Sessions" width="85" align="right">
                    <template #default="{ row }">
                        <span v-if="row.sessions">{{ row.sessions }}</span>
                        <el-tooltip v-else content="Only player.last_ip matches, no recorded session" placement="top">
                            <span class="admin-muted">last IP</span>
                        </el-tooltip>
                    </template>
                </el-table-column>
                <el-table-column label="First seen" width="140">
                    <template #default="{ row }">{{ formatDateTime(row.first_seen) }}</template>
                </el-table-column>
                <el-table-column label="Last seen" width="140">
                    <template #default="{ row }">{{ formatDateTime(row.last_seen) }}</template>
                </el-table-column>
            </el-table>
            <p class="player-admin__note admin-muted">
                Greyed out = not seen on this IP in the last 14 days (not part of the “IP shared” count).
                Sessions are recorded since 2026-08-05.
            </p>
        </el-dialog>

        <!-- Details -->
        <el-drawer v-model="detail.open" :title="detail.title || 'Player'" size="min(820px, 100vw)" append-to-body>
            <div
                v-loading="detail.loading"
                element-loading-text="Loading player…"
                class="player-admin__detail"
                :class="{ 'is-loading': detail.loading }"
            >
                <template v-if="detail.data">
                    <div class="player-admin__overview">
                    <div class="player-admin__avatar">
                        <el-image
                            v-if="detail.data.player.avatar_hash"
                            :src="avatarUrl(detail.data.player.avatar_hash)"
                            :preview-src-list="[avatarUrl(detail.data.player.avatar_hash)]"
                            preview-teleported
                            hide-on-click-modal
                            fit="cover"
                        >
                            <template #error><span class="admin-muted">no file</span></template>
                        </el-image>
                        <span v-else class="admin-muted">no avatar</span>
                        <el-tag
                            v-if="detail.data.player.avatar_blacklisted"
                            size="small"
                            type="danger"
                            disable-transitions
                        >blacklisted</el-tag>
                    </div>
                    <el-descriptions :column="2" border size="small">
                        <el-descriptions-item label="ID">{{ detail.data.player.player_id }}</el-descriptions-item>
                        <el-descriptions-item label="Status">
                            <el-tag v-if="detail.data.player.online" size="small" type="success" disable-transitions>
                                online since {{ formatDateTime(detail.data.player.online_since) }}
                            </el-tag>
                            <el-tag v-else size="small" type="info" disable-transitions>offline</el-tag>
                            <el-tag v-if="detail.data.player.banned" size="small" type="danger" disable-transitions>banned</el-tag>
                            <el-tag v-if="detail.data.player.muted" size="small" type="warning" disable-transitions>muted</el-tag>
                        </el-descriptions-item>
                        <el-descriptions-item label="Registered">{{ formatDateTime(detail.data.player.created) }}</el-descriptions-item>
                        <el-descriptions-item label="Last login">{{ formatDateTime(detail.data.player.last_login) }}</el-descriptions-item>
                        <el-descriptions-item label="Last IP">
                            <ip-cell :ip="detail.data.player.last_ip" @filter="filterByIp" />
                            <ip-type-tag v-if="detail.data.player.last_ip" :entry="ipType(detail.data.player.last_ip)" :enabled="!!detail.data.ip_info_enabled" :unknown-text="ipUnknownText()" checkable :checking="checkingIp === detail.data.player.last_ip" @check="checkIp(detail.data.player.last_ip)" />
                        </el-descriptions-item>
                        <el-descriptions-item label="Location"><geo-cell :geo="detail.data.player.geo" /></el-descriptions-item>
                        <el-descriptions-item label="Reports">
                            <reports-cell
                                :total="detail.data.player.reports.total"
                                :counts="detail.data.player.reports"
                                :recent="detail.data.player.recent_reports"
                                @show="showReports(detail.data.player)"
                            />
                            <span v-if="detail.data.player.reports.total" class="admin-muted">
                                ({{ detail.data.player.reports.open }} open)
                            </span>
                        </el-descriptions-item>
                        <el-descriptions-item label="Action">
                            <el-button
                                size="small"
                                type="danger"
                                :disabled="!detail.data.player.online"
                                @click="askKickban(detailAsRow)"
                            >Kickban</el-button>
                            <el-button v-if="detail.data.player.banned" size="small" type="success" plain @click="setBan(detailAsRow, false)">Unban</el-button>
                            <el-button v-else size="small" type="danger" plain @click="setBan(detailAsRow, true)">Ban</el-button>
                        </el-descriptions-item>
                    </el-descriptions>
                    </div>

                    <h4>Other accounts on these IPs</h4>
                    <el-table :data="detail.data.related" size="small" class="admin-table" empty-text="None.">
                        <el-table-column label="Nickname" min-width="150">
                            <template #default="{ row }">
                                <el-link type="primary" :underline="false" @click="openDetail(row)">{{ row.username }}</el-link>
                                <el-tag v-if="row.banned" size="small" type="danger" disable-transitions>banned</el-tag>
                            </template>
                        </el-table-column>
                        <el-table-column label="Shared IP(s)" min-width="220">
                            <template #default="{ row }">
                                <span v-for="ip in splitIps(row.ips)" :key="ip" class="player-admin__ip-typed">
                                    {{ ip }}<ip-type-tag :entry="ipType(ip)" :enabled="!!detail.data.ip_info_enabled" :unknown-text="ipUnknownText()" checkable :checking="checkingIp === ip" @check="checkIp(ip)" />
                                </span>
                            </template>
                        </el-table-column>
                        <el-table-column label="Last login" width="140">
                            <template #default="{ row }">{{ formatDateTime(row.last_login) }}</template>
                        </el-table-column>
                    </el-table>

                    <h4>IP addresses <span class="admin-muted">(since 2026-08-05)</span></h4>
                    <el-table :data="detail.data.ips" size="small" class="admin-table" empty-text="No sessions recorded.">
                        <el-table-column label="IP" min-width="140">
                            <template #default="{ row }"><ip-cell :ip="row.ip" @filter="filterByIp" /></template>
                        </el-table-column>
                        <el-table-column label="Type" width="130">
                            <template #default="{ row }"><ip-type-tag :entry="ipType(row.ip)" :enabled="!!detail.data.ip_info_enabled" :unknown-text="ipUnknownText()" checkable :checking="checkingIp === row.ip" @check="checkIp(row.ip)" /></template>
                        </el-table-column>
                        <el-table-column label="Location" min-width="180">
                            <template #default="{ row }"><geo-cell :geo="row.geo" /></template>
                        </el-table-column>
                        <el-table-column prop="sessions" label="Sessions" width="85" align="right" />
                        <el-table-column label="Shared" width="75" align="right">
                            <template #default="{ row }"><shared-cell :count="row.accounts_14d" :ip="row.ip" @show="showIpNicks" /></template>
                        </el-table-column>
                        <el-table-column label="Last seen" width="140">
                            <template #default="{ row }">{{ formatDateTime(row.last_seen) }}</template>
                        </el-table-column>
                    </el-table>

                    <h4>Last sessions</h4>
                    <el-table :data="detail.data.sessions" size="small" class="admin-table" empty-text="No sessions recorded.">
                        <el-table-column label="Connected" width="140">
                            <template #default="{ row }">{{ formatDateTime(row.connected_at) }}</template>
                        </el-table-column>
                        <el-table-column label="Duration" width="90" align="right">
                            <template #default="{ row }">
                                <span v-if="row.disconnected_at === null" class="player-admin__live">live</span>
                                <span v-else>{{ formatDuration(row.duration_s) }}</span>
                            </template>
                        </el-table-column>
                        <el-table-column label="IP" min-width="170">
                            <template #default="{ row }">
                                <ip-cell :ip="row.ip" @filter="filterByIp" />
                                <ip-type-tag v-if="row.ip" :entry="ipType(row.ip)" :enabled="!!detail.data.ip_info_enabled" :unknown-text="ipUnknownText()" checkable :checking="checkingIp === row.ip" @check="checkIp(row.ip)" />
                            </template>
                        </el-table-column>
                        <el-table-column label="Location" min-width="160">
                            <template #default="{ row }"><geo-cell :geo="row.geo" short /></template>
                        </el-table-column>
                        <el-table-column label="Client" min-width="150">
                            <template #default="{ row }">{{ clientLabel(row.build_id, row.platform) }}</template>
                        </el-table-column>
                    </el-table>
                </template>
            </div>
        </el-drawer>

        <ban-dialog ref="banDialog" />
    </admin-panel>
</template>

<script>
import { Search } from '@element-plus/icons-vue'
import AdminPanel from './AdminPanel.vue'
import BanDialog from './BanDialog.vue'
import BanReasonSelect from './BanReasonSelect.vue'
import {
    API_BASE,
    apiGet,
    apiPost,
    banNotice,
    formatDate,
    formatDateTime,
    listMixin,
    notice,
    reportError,
} from '../admin/adminUtils.js'
import { GeoCell, IpCell, ReportsCell, SharedCell } from '../admin/playerCells.js'
import IpTypeTag from './IpTypeTag.vue'
import SuspectTag from './SuspectTag.vue'

const PLATFORMS = ['', 'Windows', 'Linux', 'macOS', 'Android', 'iOS']
const CLIENT_TYPES = { 1: 'Qt Widget', 2: 'QML', 3: 'Web' }

const ONLINE_REFRESH_MS = 30000
/** ValidateChatRequestMessage: 1–128 Byte. */
const PM_MAX_BYTES = 128

export default {
    name: 'PlayerAdmin',
    components: { AdminPanel, BanDialog, BanReasonSelect, IpCell, IpTypeTag, GeoCell, SharedCell, ReportsCell, SuspectTag },
    mixins: [listMixin],
    emits: ['show-reports'],
    data() {
        return {
            // Startansicht: wer gerade online ist, ist im Alltag die häufigste Frage.
            mode: 'online',
            // Mixin-Defaults für die Online-Ansicht (wie in onModeChange).
            sortProp: 'online_since',
            sortOrder: 'descending',
            refreshTimer: null,
            filters: { q: '', ip: '', ip_scope: 'last', status: 'all', online: false },
            sort: 'last_login',
            dir: 'desc',
            total: 0,
            pageSize: 100,
            onlineTotal: null,
            geoip: true,
            requestNo: 0,
            debounceTimer: null,
            kick: { open: false, busy: false, row: null, resolveReports: true, reason: '' },
            pm: { open: false, busy: false, row: null, text: '' },
            // Lobby-Snapshot vom Game-Server (Bot-Login, serverseitig 60 s
            // gecacht): server_session.last_game_id wird erst beim Disconnect
            // geschrieben, die aktuelle Tischbelegung kennt nur die Lobby.
            lobbySeats: null,
            lobbyError: null,
            PM_MAX_BYTES,
            detail: { open: false, loading: false, data: null, title: '', requestId: 0 },
            clickedIp: null,
            clickedIpType: null,
            checkingIp: null,
            ipNicks: { open: false, loading: false, ip: null, geo: null, ipType: null, list: [] },
            Search,
        }
    },
    computed: {
        subtitle() {
            if (this.mode === 'online') return 'incl. guests'
            const parts = []
            if (this.filters.ip) parts.push(`IP ${this.filters.ip_scope === 'any' ? 'ever used' : 'last'}: ${this.filters.ip}`)
            if (this.filters.online) parts.push('online only')
            return parts.join(' · ')
        },
        /** Online-Zeilen um den aktuellen Tisch aus dem Lobby-Snapshot ergänzt. */
        baseRows() {
            if (this.mode !== 'online') return this.rows
            const seats = this.lobbySeats
            return this.rows.map((row) => {
                const seat = seats ? seats.get((row.username || '').toLowerCase()) : undefined
                return {
                    ...row,
                    table: seat?.table ?? null,
                    table_running: !!seat?.running,
                    table_type: seat?.type ?? null,
                    table_spectator: !!seat?.spectator,
                    table_title: seat?.table ? `${seat.table} – ${seat.running ? 'running' : 'open'} ${seat.type === 'ranking' ? 'ranking' : 'custom'} game${seat.spectator ? ', spectating' : ''}` : null,
                    // Nur wenn der Snapshot den Spieler kennt, ist "lobby" eine Aussage.
                    table_known: !!seat,
                }
            })
        },
        pmBytes() {
            return new TextEncoder().encode(this.pm.text.trim()).length
        },
        kickIp() {
            const r = this.kick.row
            return r ? r.ip || r.online_ip || r.last_ip : null
        },
        kickGeo() {
            const r = this.kick.row
            return r ? r.online_geo || r.geo || null : null
        },
        detailAsRow() {
            const p = this.detail.data?.player
            if (!p) return null
            return { ...p, ip_accounts: p.ip_accounts }
        },
    },
    mounted() {
        this.load()
        // Online-Tabelle aktuell halten; nur sichtbar und nur in der Online-Ansicht.
        this.refreshTimer = setInterval(() => {
            if (this.mode === 'online' && !document.hidden && !this.loading) this.loadOnline(true)
        }, ONLINE_REFRESH_MS)
        document.addEventListener('visibilitychange', this.onVisible)
    },
    beforeUnmount() {
        clearTimeout(this.debounceTimer)
        clearInterval(this.refreshTimer)
        document.removeEventListener('visibilitychange', this.onVisible)
    },
    methods: {
        /** Admin-Route liefert auch gesperrte (quarantänierte) Avatare aus. */
        avatarUrl(hash) {
            return `${API_BASE}/reports/avatar/image/${hash}`
        },
        /** Sprung in die Report-Liste, vorgefiltert auf diesen Spieler. */
        showReports(player) {
            const c = player.reports || {}
            this.detail.open = false
            this.$emit('show-reports', {
                player_id: player.player_id,
                username: player.username,
                gamename_reports: c.gamename || 0,
                avatar_reports: c.avatar || 0,
            })
        },
        formatDate,
        formatDateTime,
        matches(row, term) {
            return (row.username || '').toLowerCase().includes(term) || (row.ip || '').startsWith(term)
        },
        rowClass({ row }) {
            return row.banned ? 'is-banned' : ''
        },
        clientLabel(buildId, platform) {
            if (!buildId) return '—'
            const type = CLIENT_TYPES[(buildId >>> 24) & 0xff] || 'Client'
            const ver = [(buildId >>> 16) & 0xff, (buildId >>> 8) & 0xff, buildId & 0xff].join('.')
            const os = PLATFORMS[platform] || ''
            return `${type} ${ver}${os ? ' · ' + os : ''}`
        },
        formatDuration(s) {
            if (s === null || s === undefined) return '—'
            if (s < 60) return `${s}s`
            if (s < 3600) return `${Math.round(s / 60)}m`
            return `${Math.floor(s / 3600)}h ${Math.round((s % 3600) / 60)}m`
        },
        load() {
            return this.mode === 'online' ? this.loadOnline() : this.loadAccounts()
        },
        reload() {
            this.page = 1
            this.loadAccounts()
        },
        debouncedReload() {
            clearTimeout(this.debounceTimer)
            this.debounceTimer = setTimeout(() => this.reload(), 350)
        },
        async loadAccounts() {
            const no = ++this.requestNo
            this.loading = true
            try {
                const data = await apiGet('/players', {
                    ...this.filters,
                    online: this.filters.online ? 1 : 0,
                    sort: this.sort,
                    dir: this.dir,
                    page: this.page,
                    per_page: this.pageSize,
                })
                if (no !== this.requestNo) return // überholte Antwort
                if (!data.success) {
                    this.rows = []
                    this.total = 0
                    return notice(data.msg || 'Could not load players.', 'warning')
                }
                this.rows = data.list
                this.total = data.total
                this.onlineTotal = data.online_total
                this.geoip = data.geoip
            } catch (err) {
                reportError(err, 'Could not load players.')
            } finally {
                if (no === this.requestNo) this.loading = false
            }
        },
        onVisible() {
            // Zurück im Tab: sofort nachziehen statt bis zum nächsten Tick zu warten.
            if (!document.hidden && this.mode === 'online' && !this.loading) this.loadOnline(true)
        },
        async loadLobbySeats() {
            try {
                const data = await apiGet('/live/lobby')
                if (!data.success) {
                    this.lobbyError = data.msg || 'Could not read the lobby.'
                    return
                }
                const games = new Map((data.games || []).map((g) => [g.id, g]))
                const seats = new Map()
                for (const p of data.players || []) {
                    const game = p.game_id !== null ? games.get(p.game_id) : undefined
                    seats.set((p.name || '').toLowerCase(), {
                        table: p.game,
                        running: !!game?.running,
                        type: game?.type ?? null,
                        spectator: !!p.spectator,
                    })
                }
                this.lobbySeats = seats
                this.lobbyError = null
            } catch (err) {
                console.error(err)
                this.lobbyError = 'Could not read the lobby.'
            }
        },
        /** silent: Hintergrund-Refresh ohne Ladeanzeige und ohne Fehler-Popup. */
        async loadOnline(silent = false) {
            // Parallel, langsamer (Bot-Login) – die Tabelle wartet nicht darauf.
            this.loadLobbySeats()
            const no = ++this.requestNo
            if (!silent) this.loading = true
            try {
                const data = await apiGet('/players/online')
                if (no !== this.requestNo) return
                this.rows = data.success ? data.list : []
                this.onlineTotal = this.rows.length
                this.geoip = data.geoip
            } catch (err) {
                if (silent) console.error(err)
                else reportError(err, 'Could not load online players.')
            } finally {
                if (no === this.requestNo) this.loading = false
            }
        },
        onModeChange() {
            this.rows = []
            this.page = 1
            this.search = ''
            this.sortProp = 'online_since'
            this.sortOrder = 'descending'
            this.load()
        },
        onPage(p) {
            this.page = p
            if (this.mode === 'accounts') this.loadAccounts()
        },
        onPageSize(size) {
            this.pageSize = size
            this.page = 1
            if (this.mode === 'accounts') this.loadAccounts()
        },
        onServerSort({ prop, order }) {
            this.sort = order ? prop : 'last_login'
            this.dir = order === 'ascending' ? 'asc' : 'desc'
            this.reload()
        },
        filterByIp(ip) {
            this.detail.open = false
            this.mode = 'accounts'
            this.filters = { q: '', ip, ip_scope: 'any', status: 'all', online: false }
            this.reload()
            this.clickedIp = ip
            this.clickedIpType = this.ipType(ip)
            if (!this.clickedIpType) this.checkIp(ip)
        },
        async openDetail(row) {
            // Alte Daten sofort weg, sonst steht kurz der vorherige Spieler unter dem Spinner.
            const requestId = this.detail.requestId + 1
            this.detail = { open: true, loading: true, data: null, title: row.username || row.nick || '', requestId }
            try {
                const data = await apiGet(`/players/${row.player_id}`)
                // Inzwischen wurde ein anderer Spieler geöffnet (z.B. über "Other accounts").
                if (this.detail.requestId !== requestId) return
                if (!data.success) return notice(data.msg || 'Could not load player.', 'warning')
                this.detail.data = data
                this.detail.title = data.player.username
            } catch (err) {
                if (this.detail.requestId === requestId) reportError(err, 'Could not load player.')
            } finally {
                if (this.detail.requestId === requestId) this.detail.loading = false
            }
        },
        ipUnknownText() {
            const d = this.detail.data
            return d ? `Not checked – only IPs of the last ${d.ip_info_days} days (max. ${d.ip_info_max}) are looked up, or daily limit reached` : ''
        },
        /** Explizite Einzelabfrage bei ipapi.is (Klick auf IP bzw. "?"). */
        async checkIp(ip) {
            if (!ip || this.checkingIp === ip) return
            this.checkingIp = ip
            try {
                const data = await apiGet('/players/ip-type', { ip })
                if (!data.success) return notice(data.msg || 'IP check failed.', 'warning')
                if (this.detail.data && this.detail.data.ip_info) this.detail.data.ip_info[ip] = data.ip_type
                if (this.clickedIp === ip) this.clickedIpType = data.ip_type
                if (!data.ip_type) notice(data.enabled ? 'ipapi.is gave no result (daily limit?).' : 'IPAPI_IS_KEY missing.', 'warning')
            } catch (err) {
                reportError(err, 'IP check failed.')
            } finally {
                if (this.checkingIp === ip) this.checkingIp = null
            }
        },
        ipType(ip) {
            const info = this.detail.data?.ip_info
            return (ip && info && info[ip]) || null
        },
        splitIps(list) {
            return (list || '').split(',').map((s) => s.trim()).filter(Boolean)
        },
        async showIpNicks(ip) {
            if (!ip) return
            this.ipNicks = { open: true, loading: true, ip, geo: null, ipType: null, list: [] }
            try {
                const data = await apiGet('/players/ip', { ip })
                if (!data.success) return notice(data.msg || 'Could not load nicks.', 'warning')
                if (this.ipNicks.ip !== ip) return
                this.ipNicks.list = data.list
                this.ipNicks.geo = data.geo
                this.ipNicks.ipType = data.ip_type || null
            } catch (err) {
                reportError(err, 'Could not load nicks.')
            } finally {
                this.ipNicks.loading = false
            }
        },
        askMessage(row) {
            if (!row) return
            this.pm = { open: true, busy: false, row, text: '' }
        },
        async doMessage() {
            const row = this.pm.row
            const text = this.pm.text.trim()
            if (!text || this.pmBytes > PM_MAX_BYTES || this.pm.busy) return
            this.pm.busy = true
            try {
                const payload = row.player_id ? { player_id: row.player_id, text } : { nick: row.username, text }
                const data = await apiPost('/players/message', payload)
                if (data.success) {
                    this.pm.open = false
                    notice(data.msg)
                } else {
                    // Dialog offen lassen, damit der Text nicht verloren geht.
                    // in_use: eigener Account ist gerade mit dem Game-Server verbunden.
                    notice(data.msg || 'Message failed.', data.code === 'in_use' ? 'warning' : 'error')
                }
            } catch (err) {
                reportError(err, 'Message failed.')
            } finally {
                this.pm.busy = false
            }
        },
        askKickban(row) {
            if (!row) return
            this.kick = { open: true, busy: false, row, resolveReports: true, reason: '' }
        },
        async doKickban() {
            const { row, reason } = this.kick
            if (!reason) return
            this.kick.busy = true
            try {
                const payload = row.player_id
                    ? { player_id: row.player_id, reason, resolve_reports: this.kick.resolveReports ? 1 : 0 }
                    : { nick: row.username, reason }
                const data = await apiPost('/players/kickban', payload)
                this.kick.open = false
                if (data.success) {
                    banNotice(data.msg + (data.resolved_reports ? ` ${data.resolved_reports} report(s) closed.` : ''), data.mail)
                } else if (data.code === 'not_online' && row.player_id && !row.banned) {
                    this.offerDbBan(row, data.msg, reason)
                } else {
                    notice(data.msg || 'Kickban failed.', 'error')
                }
                this.refreshAfterAction(row)
            } catch (err) {
                reportError(err, 'Kickban failed.')
            } finally {
                this.kick.busy = false
            }
        },
        async offerDbBan(row, msg, kickReason) {
            const reason = await this.$refs.banDialog.ask({
                title: 'Player not online',
                message: `${msg} Ban the account in the database instead (takes effect at the next login)?`,
                confirmText: 'Ban account',
                reason: kickReason,
            })
            if (reason) await this.applyBan(row, true, reason)
        },
        async setBan(row, ban) {
            let reason = null
            if (ban) {
                reason = await this.$refs.banDialog.ask({
                    title: 'Ban account',
                    message: `Ban "${row.username}" in the database? An online player stays connected until the next login – use Kickban to remove them now.`,
                    confirmText: 'Ban account',
                })
                if (!reason) return
            }
            await this.applyBan(row, ban, reason)
        },
        async applyBan(row, ban, reason = null) {
            try {
                const data = await apiPost(`/banlist/${row.player_id}`, ban ? { action: 'ban', reason, resolve_reports: 1 } : { action: 'unban' })
                if (!data.success) return notice(data.msg || 'Action failed.', 'error')
                banNotice(ban ? `${row.username} banned.` : `${row.username} unbanned.`, data.mail)
                this.refreshAfterAction(row)
            } catch (err) {
                reportError(err, 'Action failed.')
            }
        },
        refreshAfterAction(row) {
            this.load()
            if (this.detail.open && row.player_id && this.detail.data?.player.player_id === row.player_id) this.openDetail(row)
        },
    },
}
</script>

<style scoped>
.player-admin__narrow {
    width: 130px;
}
.player-admin__ip-input {
    width: 190px;
}
.player-admin__dot {
    display: inline-block;
    width: 9px;
    height: 9px;
    border-radius: 50%;
    background: var(--el-border-color);
}
.player-admin__dot.is-online {
    background: var(--el-color-success);
    box-shadow: 0 0 0 3px var(--el-color-success-light-8);
}
:deep(.player-admin__ip) {
    font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
    font-size: 12.5px;
    cursor: pointer;
    color: inherit;
    text-decoration: none;
    border-bottom: 1px dotted var(--el-text-color-secondary);
}
:deep(.player-admin__ip:hover) {
    color: var(--el-color-primary);
}
.player-admin__ip-typed {
    display: inline-flex;
    align-items: center;
    margin-right: 10px;
    white-space: nowrap;
}
:deep(.player-admin__flag) {
    font-family: 'Twemoji Country Flags', 'Apple Color Emoji', 'Segoe UI Emoji', 'Noto Color Emoji', sans-serif;
}
.player-admin__inline-geo {
    margin-left: 8px;
}
.player-admin__table {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    max-width: 100%;
    white-space: nowrap;
}
.player-admin__table-name {
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
}
.player-admin__table-type {
    flex-shrink: 0;
}
.player-admin__table-state {
    flex-shrink: 0;
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: var(--el-color-warning);
}
.player-admin__table-state.is-running {
    background: var(--el-color-success);
}
.player-admin__pm-meta {
    display: flex;
    justify-content: space-between;
    gap: 12px;
    flex-wrap: wrap;
    margin-top: 6px;
    font-size: 12px;
}
.player-admin__pm-over {
    color: var(--el-color-danger);
    font-weight: 600;
}
.player-admin__pm-hint {
    margin: 8px 0 0;
    font-size: 12px;
}
.player-admin__note {
    margin: 10px 2px 0;
    font-size: 12px;
}
:deep(.player-admin__shared) {
    cursor: pointer;
    font: inherit;
    font-size: 12px;
}
:deep(.player-admin__shared:hover) {
    filter: brightness(0.92);
}
:deep(.player-admin__old td.el-table__cell) {
    opacity: 0.55;
}
.player-admin__overview {
    display: flex;
    gap: 12px;
    align-items: flex-start;
}
.player-admin__overview > .el-descriptions {
    flex: 1;
    min-width: 0;
}
.player-admin__avatar {
    flex: 0 0 auto;
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 4px;
    width: 96px;
    font-size: 12px;
    text-align: center;
}
.player-admin__avatar .el-image {
    width: 96px;
    height: 96px;
    border-radius: 6px;
    border: 1px solid var(--el-border-color);
    cursor: zoom-in;
}
.player-admin__avatar > .admin-muted {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 96px;
    height: 96px;
    border-radius: 6px;
    border: 1px dashed var(--el-border-color);
}
@media (max-width: 600px) {
    .player-admin__overview {
        flex-direction: column;
    }
}
.player-admin__live {
    color: var(--el-color-success);
    font-weight: 600;
}
.player-admin__detail.is-loading {
    min-height: 240px;
}
.player-admin__detail h4 {
    margin: 22px 0 8px;
}
.el-alert {
    margin: 8px 0 12px;
}
</style>

<style>
/* Tooltip-Inhalt wird per Teleport in <body> gerendert – daher nicht scoped. */
.player-admin__reports-tip {
    max-width: 380px;
    font-size: 12px;
    line-height: 1.4;
}
.player-admin__reports-head {
    margin-bottom: 6px;
}
.player-admin__reports-tip ul {
    margin: 0;
    padding: 0;
    list-style: none;
}
.player-admin__report {
    display: flex;
    align-items: center;
    gap: 6px;
    padding: 2px 0;
}
.player-admin__report-date {
    color: var(--el-text-color-secondary);
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
}
.player-admin__report-label {
    color: var(--el-text-color-secondary);
}
.player-admin__report-name {
    font-weight: 600;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.player-admin__report-avatar {
    width: 22px;
    height: 22px;
    border-radius: 3px;
    object-fit: cover;
}
.player-admin__reports-hint {
    margin-top: 6px;
}
</style>
