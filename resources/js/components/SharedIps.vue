<template>
    <div v-if="ips && ips.length" class="shared-ips">
        <span class="shared-ips__label">shared IPs:</span>
        <span v-for="ip in ips" :key="ip" class="shared-ips__ip">
            {{ ip }}
            <ip-type-tag :entry="info ? info[ip] || null : null" :enabled="enabled" />
            <el-tooltip v-if="gapOf(ip) !== null" :content="gapTooltip(ip)" placement="top">
                <el-tag size="small" class="shared-ips__gap" :type="gapOf(ip) > 24 ? 'warning' : 'success'" effect="plain" disable-transitions>
                    {{ gapLabel(ip) }}
                </el-tag>
            </el-tooltip>
        </span>
    </div>
</template>

<script>
import IpTypeTag from './IpTypeTag.vue'

export { onlyAnonymousIps } from './IpTypeTag.vue'

/** true if every shared IP with a known gap was only used > 24 h apart (and at least one is known). */
export function onlyTimeSeparatedIps(ips, gaps) {
    if (!ips || !ips.length || !gaps) return false
    const known = ips.map((ip) => gaps[ip]).filter((g) => g !== null && g !== undefined)
    return known.length > 0 && known.every((g) => g > 24)
}

export default {
    name: 'SharedIps',
    components: { IpTypeTag },
    props: {
        ips: { type: Array, default: () => [] },
        info: { type: Object, default: () => ({}) },
        enabled: { type: Boolean, default: false },
        /** ip => smallest gap in hours between two accounts' sessions (0 = same time), null = unknown */
        gaps: { type: Object, default: () => ({}) },
        /** ip => [[nickA, nickB, hours], ...] per account pair (closest first), optional */
        gapPairs: { type: Object, default: () => ({}) },
    },
    methods: {
        gapOf(ip) {
            const g = this.gaps ? this.gaps[ip] : null
            return g === undefined ? null : g
        },
        fmtGap(g) {
            if (g === 0) return 'same time'
            if (g <= 24) return `Δ ${g} h`
            return `Δ ${Math.round(g / 24)} d`
        },
        pairsOf(ip) {
            const p = this.gapPairs ? this.gapPairs[ip] : null
            return Array.isArray(p) ? p : []
        },
        gapLabel(ip) {
            const pairs = this.pairsOf(ip)
            const label = this.fmtGap(this.gapOf(ip))
            if (pairs.length < 2) return label
            const max = Math.max(...pairs.map((p) => p[2]))
            return max === this.gapOf(ip) ? label : `${label} … ${this.fmtGap(max).replace('Δ ', '')}`
        },
        gapTooltip(ip) {
            const pairs = this.pairsOf(ip)
            if (pairs.length >= 2) {
                return 'Per account pair: ' + pairs.map((p) => `${p[0]} + ${p[1]}: ${this.fmtGap(p[2])}`).join(' · ')
            }
            const g = this.gapOf(ip)
            if (g <= 24) {
                return g === 0
                    ? 'Two accounts were online from this IP at the same time.'
                    : `Two accounts used this IP within ${g} h of each other.`
            }
            return `Two accounts used this IP only ${Math.round(g / 24)} days apart. Fits an address the provider ` +
                'handed out again (mobile CGNAT, dynamic DSL) – but also one person who plays different accounts ' +
                'on different days. Weigh it yourself.'
        },
    },
}
</script>

<style scoped>
.shared-ips {
    margin: 10px 0 0;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 4px 10px;
    font-size: 0.8em;
    color: var(--el-text-color-secondary);
}
.shared-ips__gap {
    margin-left: 3px;
    vertical-align: middle;
}
.shared-ips__ip {
    display: inline-flex;
    align-items: center;
    word-break: break-all;
}
</style>
