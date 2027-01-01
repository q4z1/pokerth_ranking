<template>
    <el-dialog v-model="open" :title="title" width="min(520px, 94vw)" append-to-body destroy-on-close @closed="finish(null)">
        <p>{{ message }}</p>
        <ban-reason-select v-model="reason" />
        <p class="admin-muted">The player receives an email with this reason.</p>
        <template #footer>
            <el-button @click="open = false">Cancel</el-button>
            <el-button type="danger" :disabled="!reason" @click="confirm">{{ confirmText }}</el-button>
        </template>
    </el-dialog>
</template>

<script>
import BanReasonSelect from './BanReasonSelect.vue'

/**
 * Bestätigung vor jedem Account-Bann mit Pflichtauswahl des Grunds.
 * Aufruf per ref: `const reason = await this.$refs.banDialog.ask({ message })`,
 * null = abgebrochen.
 */
export default {
    name: 'BanDialog',
    components: { BanReasonSelect },
    data() {
        return { open: false, title: '', message: '', confirmText: '', reason: '', resolve: null }
    },
    beforeUnmount() {
        this.finish(null)
    },
    methods: {
        ask({ message, title = 'Ban player', confirmText = 'Ban player', reason = '' }) {
            this.finish(null)
            Object.assign(this, { open: true, title, message, confirmText, reason })
            return new Promise((resolve) => {
                this.resolve = resolve
            })
        },
        confirm() {
            this.finish(this.reason)
            this.open = false
        },
        finish(reason) {
            this.resolve?.(reason)
            this.resolve = null
        },
    },
}
</script>
