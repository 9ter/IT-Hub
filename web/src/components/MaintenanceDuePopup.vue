<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { api } from '@/api'
import { auth, toast } from '@/store'
import { maintMonthNames, snooze, snoozed, type MaintDue, type MaintYear } from '@/maintenance'
import MaintenanceReview from './MaintenanceReview.vue'

/**
 * FM-IT-006 month-end reminder for the admin area: from the last days of each month (and for
 * up to 3 earlier months still unchecked) the month-check popup opens by itself.
 * "Later" hides it until tomorrow for this admin in this browser.
 */
const route = useRoute()
const due = ref<MaintDue | null>(null)
let today = '', lastCheck = 0, timer: number | undefined
const CHECK_EVERY_MS = 10 * 60 * 1000

async function check(force = false) {
  if (!auth.admin || due.value || route.name === 'maintenance-plan') return
  if (!force && Date.now() - lastCheck < CHECK_EVERY_MS) return
  lastCheck = Date.now()
  try {
    const r = await api.get<{ due: MaintDue[]; today: string }>('/admin/maintenance-plan/due')
    today = r.today
    const id = auth.admin?.id ?? 0
    const next = r.due.find(d => !snoozed(id, d, r.today))
    if (next && route.name !== 'maintenance-plan') due.value = next
  } catch { /* reminder only — try again on the next check */ }
}
function later() {
  if (due.value && auth.admin) snooze(auth.admin.id, due.value, today)
  due.value = null
}
function saved(d: MaintYear) {
  toast(`บันทึกผลตรวจแผนบำรุงรักษาเดือน${maintMonthNames[(due.value?.month ?? 1) - 1]} ${d.year} แล้ว`)
  due.value = null
  lastCheck = 0
  check(true) // another month may still be waiting
}
const onFocus = () => check()
watch(() => route.name, (name) => { if (name === 'maintenance-plan') due.value = null; else check() })
onMounted(() => { check(true); window.addEventListener('focus', onFocus); timer = window.setInterval(() => check(), CHECK_EVERY_MS) })
onBeforeUnmount(() => { window.removeEventListener('focus', onFocus); window.clearInterval(timer) })
</script>

<template>
  <MaintenanceReview v-if="due" :key="`${due.year}-${due.month}`" :year="due.year" :month="due.month" :overdue="due.overdue" popup @later="later" @close="later" @saved="saved" />
</template>
