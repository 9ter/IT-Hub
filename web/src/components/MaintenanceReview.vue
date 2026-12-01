<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { api, ApiError } from '@/api'
import { auth } from '@/store'
import { fmtDateTime, fmtFormDate } from '@/format'
import {
  hasWeek, maintMonthNames, maintSections, suggestedWeeks, toggleWeek, weekCount,
  type MaintMonth, type MaintMonthTask, type MaintYear,
} from '@/maintenance'
import Icon from './Icon.vue'
import Modal from './Modal.vue'

/** FM-IT-006 month-end check: tick what was actually done (A) per task and week, then save who checked. */
const props = defineProps<{ year: number; month: number; popup?: boolean; overdue?: boolean }>()
const emit = defineEmits<{ close: []; later: []; saved: [data: MaintYear] }>()

const data = ref<MaintMonth | null>(null)
const loading = ref(true), saving = ref(false), error = ref('')
const errors = ref<Record<string, string>>({})
const actual = reactive<Record<number, number>>({})
const form = reactive({ checked_on: '', checker: '', notes: '' })
const initial = ref('')

const title = computed(() => `${props.popup ? 'ถึงรอบตรวจ' : 'ตรวจ'}แผนบำรุงรักษาเดือน${maintMonthNames[props.month - 1]} ${props.year}`)
const sections = computed(() => maintSections(data.value?.tasks ?? []))
const snapshot = () => JSON.stringify([actual, form])
const dirty = computed(() => !!data.value && snapshot() !== initial.value)
const doneTasks = computed(() => (data.value?.tasks ?? []).filter(t => actual[t.id]).length)
const weekLabel = (w: { from: string; to: string }) => `${Number(w.from.slice(8))}–${Number(w.to.slice(8))}`
const hintRows = computed(() => {
  const h = data.value?.hints
  if (!h) return []
  return [
    { label: 'Backup (FM-IT-005)', values: h.backups },
    { label: 'แจ้งซ่อม (FM-IT-003)', values: h.repairs },
    ...(h.pm.some(Boolean) ? [{ label: 'บำรุงรักษา PM (FM-IT-004)', values: h.pm }] : []),
  ]
})

async function load() {
  loading.value = true; error.value = ''
  try {
    const d = await api.get<MaintMonth>(`/admin/maintenance-plan/${props.year}/months/${props.month}`)
    data.value = d
    for (const t of d.tasks) actual[t.id] = t.actual
    form.checked_on = d.review?.checked_on || d.today
    form.checker = d.review?.checker || auth.admin?.display_name || ''
    form.notes = d.review?.notes || ''
    initial.value = snapshot()
  } catch (e) { error.value = (e as Error).message }
  finally { loading.value = false }
}
function toggle(t: MaintMonthTask, w: number) { actual[t.id] = toggleWeek(actual[t.id] ?? 0, w) }
function followPlan() {
  let n = 0
  for (const t of data.value?.tasks ?? []) if (!actual[t.id] && t.plan) { actual[t.id] = suggestedWeeks(t.frequency, t.plan); n++ }
  error.value = n ? '' : 'ทุกหัวข้อมีผลการดำเนินงานแล้ว'
}
function clearAll() { for (const t of data.value?.tasks ?? []) actual[t.id] = 0 }

async function save() {
  if (!data.value || saving.value) return
  saving.value = true; error.value = ''; errors.value = {}
  try {
    const d = await api.post<MaintYear>(`/admin/maintenance-plan/${props.year}/months/${props.month}/review`, {
      actual: { ...actual }, checked_on: form.checked_on, checker: form.checker, notes: form.notes,
    })
    emit('saved', d)
  } catch (e) {
    if (e instanceof ApiError && Object.keys(e.errors).length) errors.value = e.errors
    error.value = (e as Error).message
  } finally { saving.value = false }
}
function close() {
  if (props.popup) { emit('later'); return }
  if (dirty.value && !window.confirm('มีผลการตรวจที่ยังไม่บันทึก ต้องการปิดหรือไม่?')) return
  emit('close')
}
onMounted(load)
</script>

<template>
  <Modal :title="title" xl @close="close">
    <p v-if="loading" class="text-slate-500">กำลังโหลด...</p>
    <template v-else-if="data">
      <div v-if="popup" :class="['mb-4 flex gap-3 rounded-xl p-3 text-sm', overdue ? 'bg-red-50 text-red-800 dark:bg-red-900/40 dark:text-red-200' : 'bg-amber-50 text-amber-900 dark:bg-amber-900/30 dark:text-amber-200']">
        <Icon name="calendar" :size="20" class="shrink-0" />
        <p>{{ overdue ? `เลยรอบตรวจเดือน${maintMonthNames[month - 1]}แล้ว` : 'ใกล้สิ้นเดือนแล้ว' }} กรุณาตรวจ <b>{{ data.form.code }} {{ data.form.title }}</b> และทำเครื่องหมายสัปดาห์ที่ดำเนินการจริง (A) แล้วกดบันทึก</p>
      </div>
      <p v-else-if="data.review" class="mb-3 text-sm text-slate-500 dark:text-slate-400">
        {{ data.review.source === 'import' ? 'ผลเดือนนี้มาจากเอกสาร Excel เดิม' : `ตรวจแล้วโดย ${data.review.checker} วันที่ ${fmtFormDate(data.review.checked_on)}` }}<template v-if="data.review.updated_by_name"> · บันทึกโดย {{ data.review.updated_by_name }} {{ fmtDateTime(data.review.updated_at) }}</template> — แก้ไขแล้วบันทึกซ้ำได้
      </p>

      <div class="table-wrap">
        <table class="table maint-check">
          <thead>
            <tr>
              <th>หัวข้อการดำเนินงาน</th><th class="hidden sm:table-cell">ความถี่</th>
              <th v-for="(w, i) in data.weeks" :key="i" class="w-12 !px-1 text-center sm:w-20 sm:!px-3"><span class="sm:hidden">ส.</span><span class="hidden sm:inline">สัปดาห์ </span>{{ i + 1 }}<span class="hidden text-[11px] font-normal text-slate-500 sm:block dark:text-slate-400">วันที่ {{ weekLabel(w) }}</span></th>
            </tr>
            <tr v-for="h in hintRows" :key="h.label" class="text-xs">
              <th class="!px-2 font-normal normal-case whitespace-normal text-slate-500 dark:text-slate-400 sm:!px-4">ข้อมูลในระบบ: {{ h.label }}</th><th class="hidden sm:table-cell"></th>
              <th v-for="(n, i) in h.values" :key="i" :class="['!px-1 text-center font-normal sm:!px-3', n ? 'text-green-700 dark:text-green-400' : 'text-slate-400']">{{ n ? n : '—' }}</th>
            </tr>
          </thead>
          <tbody v-for="(s, si) in sections" :key="si">
            <tr><td colspan="6" class="bg-slate-50 dark:bg-slate-900/50 font-semibold text-red-700 dark:text-red-400">{{ si + 1 }}. {{ s.title }}</td></tr>
            <tr v-for="t in s.tasks" :key="t.id">
              <td class="min-w-36 !px-2 whitespace-pre-line text-sm sm:min-w-56 sm:!px-4">{{ t.task }}<span class="block text-xs text-slate-500 dark:text-slate-400 sm:hidden">{{ t.frequency }}</span></td>
              <td class="hidden sm:table-cell whitespace-nowrap text-xs text-slate-600 dark:text-slate-300">{{ t.frequency || '—' }}<span class="block text-slate-400">ทำ {{ weekCount(actual[t.id] ?? 0) }} สัปดาห์</span></td>
              <td v-for="w in 4" :key="w" class="!px-1 text-center sm:!px-3">
                <span :class="['mx-auto mb-1 block h-1.5 w-9 rounded-full sm:w-12', hasWeek(t.plan, w - 1) ? 'bg-indigo-700 dark:bg-indigo-400' : 'bg-transparent']" :title="hasWeek(t.plan, w - 1) ? 'P: มีแผน' : 'ไม่มีแผน'" />
                <button type="button" :aria-pressed="hasWeek(actual[t.id], w - 1)" :aria-label="`A สัปดาห์ ${w}: ${t.task.split('\n')[0]}`" :disabled="saving"
                  :class="['h-9 w-9 rounded-lg border text-sm font-bold transition sm:w-12', hasWeek(actual[t.id], w - 1) ? 'maint-done border-amber-500 text-slate-900' : 'border-slate-300 text-slate-400 hover:bg-slate-100 dark:border-slate-600 dark:hover:bg-slate-700']"
                  @click="toggle(t, w - 1)">{{ hasWeek(actual[t.id], w - 1) ? '✓' : '' }}</button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <p class="mt-2 text-xs text-slate-500 dark:text-slate-400"><span class="inline-block h-1.5 w-6 rounded-full bg-indigo-700 align-middle dark:bg-indigo-400" /> P = แผน · <span class="maint-done inline-block h-3 w-6 rounded border border-amber-500 align-middle" /> A = ทำจริง (กดเพื่อทำเครื่องหมาย กดซ้ำเพื่อล้าง) · ทำแล้ว {{ doneTasks }}/{{ data.tasks.length }} หัวข้อ</p>

      <div class="mt-3 flex flex-wrap gap-2">
        <button type="button" class="btn-secondary" :disabled="saving" @click="followPlan"><Icon name="check" :size="16" /> หัวข้อที่ยังว่าง = ทำตามแผน</button>
        <button type="button" class="btn-ghost" :disabled="saving" @click="clearAll">ล้างทั้งหมด</button>
      </div>

      <div class="mt-4 grid gap-3 sm:grid-cols-3">
        <label class="block"><span class="label">วันที่ตรวจ *</span><input v-model="form.checked_on" type="date" class="input" :class="{ 'input-error': errors.checked_on }" />
          <span v-if="errors.checked_on" class="mt-1 block text-sm text-red-600">{{ errors.checked_on }}</span></label>
        <label class="block"><span class="label">ผู้ตรวจ *</span><input v-model="form.checker" maxlength="100" class="input" list="maint-review-names" :class="{ 'input-error': errors.checker }" />
          <span v-if="errors.checker" class="mt-1 block text-sm text-red-600">{{ errors.checker }}</span></label>
        <label class="block"><span class="label">หมายเหตุ</span><input v-model="form.notes" maxlength="500" class="input" /></label>
      </div>
      <datalist id="maint-review-names"><option v-for="n in data.names" :key="n" :value="n" /></datalist>
    </template>
    <p v-if="error" role="alert" class="mt-3 rounded-xl bg-red-50 dark:bg-red-900/40 p-3 text-sm text-red-700 dark:text-red-300">{{ error }}</p>
    <div class="mt-5 flex flex-wrap items-center justify-end gap-2">
      <RouterLink v-if="popup" :to="{ name: 'maintenance-plan', query: { year: String(year) } }" class="btn-ghost mr-auto" @click="emit('later')">เปิดแผนทั้งปี</RouterLink>
      <button type="button" class="btn-secondary" :disabled="saving" @click="close">{{ popup ? 'เตือนอีกครั้งพรุ่งนี้' : 'ยกเลิก' }}</button>
      <button type="button" class="btn-primary" :disabled="!data || saving" @click="save">{{ saving ? 'กำลังบันทึก...' : 'บันทึกผลการตรวจ' }}</button>
    </div>
  </Modal>
</template>

<style scoped>
.maint-done{background-color:#fde047;background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='8' height='8'%3E%3Cpath d='M0 0L8 8M8 0L0 8' stroke='%23000' stroke-width='.8' stroke-opacity='.4'/%3E%3C/svg%3E");background-size:6px 6px}
</style>
