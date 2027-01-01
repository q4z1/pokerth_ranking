<template>
    <el-select
        :model-value="modelValue"
        class="ban-reason-select"
        placeholder="Select a reason"
        :loading="loading"
        @update:model-value="$emit('update:modelValue', $event)"
    >
        <el-option-group v-for="group in groups" :key="group.label" :label="group.label">
            <el-option v-for="r in group.options" :key="r.value" :label="r.label" :value="r.value" />
        </el-option-group>
    </el-select>
    <p class="admin-muted">{{ hint }}</p>
</template>

<script>
import { loadBanReasons, reportError } from '../admin/adminUtils.js'

/** Auswahl des Ban-Grunds, gruppiert nach Ranking Rules / Chat Rules. */
export default {
    name: 'BanReasonSelect',
    props: {
        modelValue: { type: String, default: '' },
        guest: { type: Boolean, default: false },
    },
    emits: ['update:modelValue'],
    data() {
        return { reasons: [], loading: false }
    },
    computed: {
        hint() {
            if (this.guest) return 'Guests have no email address – the reason is only logged.'
            const selected = this.reasons.find((r) => r.value === this.modelValue)
            if (selected && !selected.mail) return 'No email is sent for this reason.'
            return 'The player receives an email with this reason.'
        },
        groups() {
            const groups = new Map()
            for (const r of this.reasons) {
                if (!groups.has(r.group)) groups.set(r.group, { label: r.group, options: [] })
                groups.get(r.group).options.push(r)
            }
            return [...groups.values()]
        },
    },
    async mounted() {
        this.loading = true
        try {
            this.reasons = await loadBanReasons()
        } catch (err) {
            reportError(err, 'Could not load the ban reasons.')
        } finally {
            this.loading = false
        }
    },
}
</script>

<style scoped>
.ban-reason-select {
    width: 100%;
}
</style>
