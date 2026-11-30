<template>
    <div v-if="ips && ips.length" class="shared-ips">
        <span class="shared-ips__label">shared IPs:</span>
        <span v-for="ip in ips" :key="ip" class="shared-ips__ip">
            {{ ip }}
            <ip-type-tag :entry="info ? info[ip] || null : null" :enabled="enabled" />
        </span>
    </div>
</template>

<script>
import IpTypeTag from './IpTypeTag.vue'

export { onlyAnonymousIps } from './IpTypeTag.vue'

export default {
    name: 'SharedIps',
    components: { IpTypeTag },
    props: {
        ips: { type: Array, default: () => [] },
        info: { type: Object, default: () => ({}) },
        enabled: { type: Boolean, default: false },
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
.shared-ips__ip {
    display: inline-flex;
    align-items: center;
    word-break: break-all;
}
</style>
