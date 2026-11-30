<template>
    <el-tooltip :content="tooltip" placement="top">
        <el-tag size="small" class="ip-type-tag" :type="tagType" :effect="anon ? 'dark' : 'plain'" disable-transitions>
            {{ entry ? entry.label : '?' }}
        </el-tag>
    </el-tooltip>
</template>

<script>
/**
 * Einstufung einer IP aus App\Services\IpReputationService (ipapi.is):
 * private / VPN / Proxy / Tor / Relay / Hosting / LAN, "?" = unbekannt.
 */
export const ANON_KINDS = ['vpn', 'proxy', 'tor', 'relay', 'hosting']

/** true if every shared IP is classified and all are VPN/proxy/Tor/hosting. */
export function onlyAnonymousIps(ips, info) {
    if (!ips || !ips.length || !info) return false
    const known = ips.map((ip) => info[ip]).filter(Boolean)
    return known.length === ips.length && known.every((e) => ANON_KINDS.includes(e.kind))
}

export default {
    name: 'IpTypeTag',
    props: {
        /** {kind,label,detail} or null */
        entry: { type: Object, default: null },
        enabled: { type: Boolean, default: true },
    },
    computed: {
        anon() {
            return !!this.entry && ANON_KINDS.includes(this.entry.kind)
        },
        tagType() {
            const k = this.entry?.kind
            if (!k || k === 'lan') return 'info'
            if (k === 'private') return 'success'
            if (k === 'hosting' || k === 'relay') return 'warning'
            return 'danger'
        },
        tooltip() {
            const e = this.entry
            if (!e) {
                return this.enabled
                    ? 'Unknown (ipapi.is lookup failed or daily limit reached)'
                    : 'Unknown – set IPAPI_IS_KEY in .env to classify IPs'
            }
            return e.detail ? `${e.label}: ${e.detail}` : e.label
        },
    },
}
</script>

<style scoped>
.ip-type-tag {
    margin-left: 4px;
    vertical-align: middle;
}
</style>
