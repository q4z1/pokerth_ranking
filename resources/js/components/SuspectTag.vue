<template>
    <el-popover v-if="suspect" trigger="hover" placement="top" :width="300">
        <template #reference>
            <el-tag size="small" type="warning" disable-transitions>suspect</el-tag>
        </template>
        <div class="suspect-tip">
            <div v-if="suspect.avatar">Uses a blacklisted avatar.</div>
            <template v-if="suspect.accounts.length">
                <div>Shared an IP with:</div>
                <div v-for="a in suspect.accounts" :key="a.player_id">
                    <el-link type="primary" :underline="false" @click="$emit('open', a)">{{ a.username }}</el-link>
                    ({{ a.banned ? 'banned' : 'muted' }}) – {{ a.ips.join(', ') }}
                </div>
            </template>
            <div class="admin-muted">Hint only, not proof.</div>
        </div>
    </el-popover>
</template>

<script>
/** Markierung "mögliche Bann-/Mute-Umgehung" (Daten: App\Services\EvasionSuspects). */
export default {
    name: 'SuspectTag',
    props: { suspect: { type: Object, default: null } },
    emits: ['open'],
}
</script>

<style scoped>
.suspect-tip {
    font-size: 12px;
    line-height: 1.5;
    text-align: left;
    overflow-wrap: anywhere;
}
</style>
