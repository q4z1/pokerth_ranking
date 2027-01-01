<template>
    <admin-panel
        :title="title"
        :subtitle="subtitle"
        :count="filteredRows.length"
        :loading="loading"
        :total="filteredRows.length"
        :page="page"
        :page-size="pageSize"
        @refresh="load"
        @update:page="page = $event"
        @update:pageSize="onPageSizeChange"
    >
        <template #toolbar>
            <el-input
                v-model="search"
                class="admin-toolbar__search"
                placeholder="Search player or content"
                :prefix-icon="Search"
                clearable
            />
            <el-select v-model="stateFilter" class="admin-toolbar__select" placeholder="Status">
                <el-option label="Open only" value="open" />
                <el-option label="All" value="all" />
                <el-option v-for="(meta, key) in states" :key="key" :label="meta.label" :value="Number(key)" />
            </el-select>
            <el-tooltip content="Only players with repeated reports" placement="top">
                <el-checkbox v-model="repeatOnly" border>Repeat offenders</el-checkbox>
            </el-tooltip>
            <el-tooltip
                content="Archived reports are hidden from this list but still count towards the player's offences"
                placement="top"
            >
                <el-checkbox v-model="showArchived" border>Archived ({{ archivedCount }})</el-checkbox>
            </el-tooltip>
        </template>

        <template v-if="selection.length" #bulk>
            <span class="admin-bulk__label">{{ selection.length }} selected</span>
            <el-button size="small" :icon="Close" @click="setState(selection, STATE_IGNORED)">Ignore</el-button>
            <el-button size="small" :icon="Warning" @click="setState(selection, STATE_WARNED)">Mark warned</el-button>
            <el-button
                v-if="type === 'avatar'"
                size="small"
                :icon="Picture"
                type="danger"
                plain
                @click="blacklistAvatars(selection)"
            >
                Blacklist avatar
            </el-button>
            <el-button v-if="showArchived" size="small" :icon="FolderRemove" @click="archiveReports(selection, false)">
                Restore
            </el-button>
            <el-button v-else size="small" :icon="FolderAdd" @click="archiveReports(selection, true)">Archive</el-button>
            <el-button size="small" text @click="clearSelection">Clear</el-button>
        </template>

        <el-table
            ref="table"
            v-loading="loading"
            class="admin-table"
            :data="pagedRows"
            :row-class-name="rowClass"
            row-key="id"
            stripe
            :empty-text="emptyText"
            :default-sort="{ prop: 'timestamp', order: 'descending' }"
            @selection-change="selection = $event"
            @sort-change="onSortChange"
        >
            <el-table-column type="selection" width="42" :reserve-selection="false" />
            <el-table-column prop="id" label="ID" width="80" sortable="custom" />
            <el-table-column prop="timestamp" label="Reported" width="150" sortable="custom">
                <template #default="{ row }">{{ formatDateTime(row.timestamp) }}</template>
            </el-table-column>

            <el-table-column label="Player" min-width="180">
                <template #default="{ row }">
                    <player-ref :player="row.creator" :offences="row.offences" />
                </template>
            </el-table-column>

            <el-table-column :label="contentLabel" min-width="200">
                <template #default="{ row }">
                    <div v-if="type === 'avatar'" class="admin-avatar__cell">
                        <el-image
                            class="admin-avatar"
                            :src="avatarUrl(row)"
                            :preview-src-list="[avatarUrl(row)]"
                            preview-teleported
                            fit="contain"
                        >
                            <template #error><span class="admin-avatar__missing">missing</span></template>
                        </el-image>
                        <el-tag v-if="row.blacklisted" type="danger" size="small" disable-transitions>
                            blacklisted
                        </el-tag>
                    </div>
                    <code v-else class="admin-code">{{ row.game_name }}</code>
                </template>
            </el-table-column>

            <el-table-column label="Reported by" min-width="150">
                <template #default="{ row }"><player-ref :player="row.reporter" /></template>
            </el-table-column>

            <el-table-column label="Status" width="120">
                <template #default="{ row }">
                    <el-tag :type="stateMeta(row.state).type" size="small" disable-transitions>
                        {{ stateMeta(row.state).label }}
                    </el-tag>
                </template>
            </el-table-column>

            <el-table-column label="Action" width="200" align="right">
                <template #default="{ row }">
                    <el-button
                        v-if="row.creator && row.creator.exists && !row.creator.banned"
                        size="small"
                        type="danger"
                        @click="banCreator(row)"
                    >
                        Ban
                    </el-button>
                    <el-button
                        v-else-if="row.creator && row.creator.banned"
                        size="small"
                        type="success"
                        plain
                        @click="unbanCreator(row)"
                    >
                        Unban
                    </el-button>
                    <el-dropdown trigger="click" @command="(cmd) => rowCommand(cmd, row)">
                        <el-button size="small" :icon="MoreFilled" />
                        <template #dropdown>
                            <el-dropdown-menu>
                                <el-dropdown-item command="ignore" :disabled="row.state === STATE_IGNORED">
                                    Ignore report
                                </el-dropdown-item>
                                <el-dropdown-item command="warn" :disabled="row.state === STATE_WARNED">
                                    Mark player warned
                                </el-dropdown-item>
                                <el-dropdown-item command="spam" :disabled="row.state === STATE_REPORTER_SPAM">
                                    Flag as report spam
                                </el-dropdown-item>
                                <el-dropdown-item
                                    v-if="type === 'avatar'"
                                    command="blacklist"
                                    :disabled="row.blacklisted"
                                >
                                    {{ row.blacklisted ? 'Avatar already blacklisted' : 'Blacklist avatar' }}
                                </el-dropdown-item>
                                <el-dropdown-item command="reopen" :disabled="row.state === STATE_NEW" divided>
                                    Reopen
                                </el-dropdown-item>
                                <el-dropdown-item v-if="row.archived" command="unarchive">Restore from archive</el-dropdown-item>
                                <el-dropdown-item v-else command="archive">Archive report</el-dropdown-item>
                            </el-dropdown-menu>
                        </template>
                    </el-dropdown>
                </template>
            </el-table-column>
        </el-table>

        <ban-dialog ref="banDialog" />
    </admin-panel>
</template>

<script>
import { Close, FolderAdd, FolderRemove, MoreFilled, Picture, Search, Warning } from '@element-plus/icons-vue'
import AdminPanel from './AdminPanel.vue'
import BanDialog from './BanDialog.vue'
import PlayerRef from './PlayerRef.vue'
import {
    API_BASE,
    REPEAT_THRESHOLD,
    REPORT_STATES,
    STATE_IGNORED,
    STATE_NEW,
    STATE_REPORTER_SPAM,
    STATE_WARNED,
    apiGet,
    apiPost,
    banNotice,
    confirmAction,
    formatDateTime,
    listMixin,
    notice,
    reportError,
    stateMeta,
} from '../admin/adminUtils.js'

export default {
    name: 'ReportsTable',
    components: { AdminPanel, BanDialog, PlayerRef },
    mixins: [listMixin],
    props: {
        /** 'gamename' oder 'avatar' */
        type: { type: String, required: true },
        /** Vorbelegte Suche, z.B. beim Sprung aus der Offender-Liste. */
        preset: { type: String, default: '' },
    },
    emits: ['changed'],
    data() {
        return {
            stateFilter: 'open',
            repeatOnly: false,
            showArchived: false,
            archivedCount: 0,
            selection: [],
            sortProp: 'timestamp',
            sortOrder: 'descending',
            states: REPORT_STATES,
            Close,
            FolderAdd,
            FolderRemove,
            MoreFilled,
            Picture,
            Search,
            Warning,
            STATE_NEW,
            STATE_IGNORED,
            STATE_WARNED,
            STATE_REPORTER_SPAM,
        }
    },
    computed: {
        title() {
            return this.type === 'avatar' ? 'Avatar reports' : 'Table name reports'
        },
        subtitle() {
            if (this.showArchived) return `${this.rows.length} archived`
            const open = this.rows.filter((r) => r.state === STATE_NEW).length
            return `${open} open of ${this.rows.length}`
        },
        contentLabel() {
            return this.type === 'avatar' ? 'Avatar' : 'Table name'
        },
        emptyText() {
            return this.loading ? 'Loading…' : 'No reports match the current filter.'
        },
        baseRows() {
            return this.rows.filter((row) => {
                if (this.stateFilter === 'open' && row.state !== STATE_NEW) return false
                if (typeof this.stateFilter === 'number' && row.state !== this.stateFilter) return false
                if (this.repeatOnly && (row.offences?.total ?? 0) < REPEAT_THRESHOLD) return false
                return true
            })
        },
    },
    watch: {
        type: {
            handler() {
                this.selection = []
                this.load()
            },
        },
        showArchived() {
            this.selection = []
            // Im Archiv ist "Open only" meist leer – dort standardmäßig alles zeigen.
            if (this.showArchived && this.stateFilter === 'open') this.stateFilter = 'all'
            this.load()
        },
        preset: {
            immediate: true,
            handler(value) {
                if (value) {
                    this.search = value
                    this.stateFilter = 'all'
                }
            },
        },
    },
    mounted() {
        this.load()
    },
    methods: {
        formatDateTime,
        stateMeta,
        avatarUrl(row) {
            // Bewusst nicht /images/avatars/game/… : gesperrte Avatare liegen dort
            // nicht mehr, sollen für den Moderator aber sichtbar bleiben.
            return `${API_BASE}/reports/avatar/image/${row.avatar_hash}`
        },
        rowClass({ row }) {
            if (row.creator?.banned) return 'is-banned'
            if ((row.offences?.total ?? 0) >= REPEAT_THRESHOLD) return 'is-repeat'
            return ''
        },
        matches(row, term) {
            return (
                String(row.id).includes(term) ||
                (row.game_name || '').toLowerCase().includes(term) ||
                (row.creator?.username || '').toLowerCase().includes(term) ||
                (row.reporter?.username || '').toLowerCase().includes(term)
            )
        },
        clearSelection() {
            this.$refs.table?.clearSelection()
            this.selection = []
        },
        async load() {
            this.loading = true
            try {
                const data = await apiGet(`/reports/${this.type}`, this.showArchived ? { archived: 1 } : {})
                if (data.success) {
                    this.rows = data.list
                    this.archivedCount = data.archived_count ?? 0
                } else {
                    this.rows = []
                    notice(data.msg || 'Could not load reports.', 'warning')
                }
            } catch (err) {
                reportError(err, 'Could not load reports.')
            } finally {
                this.loading = false
                this.clearSelection()
            }
        },
        rowCommand(command, row) {
            const map = {
                ignore: STATE_IGNORED,
                warn: STATE_WARNED,
                spam: STATE_REPORTER_SPAM,
                reopen: STATE_NEW,
            }
            if (command === 'archive') return this.archiveReports([row], true)
            if (command === 'unarchive') return this.archiveReports([row], false)
            if (command === 'blacklist') return this.blacklistAvatars([row])
            return this.setState([row], map[command])
        },
        async blacklistAvatars(rows) {
            const targets = rows.filter((r) => !r.blacklisted)
            if (!targets.length) return notice('All selected avatars are already blacklisted.', 'info')

            const hashes = [...new Set(targets.map((r) => r.avatar_hash))]
            try {
                await confirmAction(
                    `Blacklist ${hashes.length} avatar(s)? ` +
                        'The image is removed from the public avatar directory and the game server ' +
                        'will stop distributing it. Players currently using it lose their avatar on the site.',
                    'Blacklist avatar',
                    { confirmButtonText: 'Blacklist', confirmButtonClass: 'el-button--danger' }
                )
            } catch {
                return
            }
            try {
                const ids = targets.map((r) => r.id)
                const data = await apiPost(`/reports/${this.type}`, { action: 'blacklist', ids })
                if (!data.success) return notice(data.msg || 'Blacklisting failed.', 'error')
                // Alle Zeilen mit denselben Hashes mitziehen, nicht nur die ausgewählten.
                this.rows.forEach((r) => {
                    if (hashes.includes(r.avatar_hash)) r.blacklisted = true
                })
                this.clearSelection()
                notice(data.msg)
                this.$emit('changed')
            } catch (err) {
                reportError(err, 'Blacklisting failed.')
            }
        },
        async setState(rows, state) {
            const ids = rows.map((r) => r.id)
            try {
                const data = await apiPost(`/reports/${this.type}`, { action: 'state', state, ids })
                if (!data.success) return notice(data.msg || 'Update failed.', 'error')
                rows.forEach((row) => {
                    const target = this.rows.find((r) => r.id === row.id)
                    if (target) target.state = state
                })
                this.clearSelection()
                notice(data.msg)
            } catch (err) {
                reportError(err, 'Update failed.')
            }
        },
        /**
         * Archivieren statt löschen: die Reports verschwinden aus der Liste, zählen
         * aber weiter für die Wiederholungstäter-Statistik. Wiederherstellen jederzeit.
         */
        async archiveReports(rows, archive) {
            const ids = rows.map((r) => r.id)
            try {
                const data = await apiPost(`/reports/${this.type}`, { action: archive ? 'archive' : 'unarchive', ids })
                if (!data.success) return notice(data.msg || 'Update failed.', 'error')
                this.rows = this.rows.filter((r) => !ids.includes(r.id))
                this.archivedCount = Math.max(0, this.archivedCount + (archive ? 1 : -1) * (data.affected ?? 0))
                this.clearSelection()
                notice(data.msg)
                this.$emit('changed')
            } catch (err) {
                reportError(err, 'Update failed.')
            }
        },
        async banCreator(row) {
            const o = row.offences || { total: 0, gamename: 0, avatar: 0 }
            const reason = await this.$refs.banDialog.ask({
                message:
                    `Ban "${row.creator.username}"? ` +
                        `${o.total} report(s) in total — ${o.gamename} table name, ${o.avatar} avatar. ` +
                        'All open reports against this player will be closed as "creator banned".',
                reason: this.type === 'avatar' ? 'avatar' : 'table_name',
            })
            if (!reason) return
            try {
                const data = await apiPost(`/banlist/${row.creator.player_id}`, {
                    action: 'ban',
                    reason,
                    resolve_reports: 1,
                })
                if (!data.success) return notice(data.msg || 'Ban failed.', 'error')
                banNotice(`${row.creator.username} banned — ${data.resolved_reports ?? 0} report(s) closed.`, data.mail)
                this.$emit('changed')
                this.load()
            } catch (err) {
                reportError(err, 'Ban failed.')
            }
        },
        async unbanCreator(row) {
            try {
                const data = await apiPost(`/banlist/${row.creator.player_id}`, { action: 'unban' })
                if (!data.success) return notice(data.msg || 'Unban failed.', 'error')
                notice(`${row.creator.username} unbanned.`)
                this.$emit('changed')
                this.load()
            } catch (err) {
                reportError(err, 'Unban failed.')
            }
        },
    },
}
</script>
