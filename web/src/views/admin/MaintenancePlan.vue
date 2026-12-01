<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref } from 'vue'
import { onBeforeRouteLeave, useRoute, useRouter } from 'vue-router'
import { api, ApiError } from '@/api'
import { toast } from '@/store'
import { fmtDateTime, fmtFormDate } from '@/format'
import { hasWeek, maintMonthNames, maintMonths, maintSections, toggleWeek, type MaintTask, type MaintYear } from '@/maintenance'
import Icon from '@/components/Icon.vue'
import Modal from '@/components/Modal.vue'
import MaintenanceReview from '@/components/MaintenanceReview.vue'
import MaintenancePlanPrint from '@/components/MaintenancePlanPrint.vue'

const route = useRoute(), router = useRouter()
const data = ref<MaintYear | null>(null)
const loading = ref(false), error = ref(''), printing = ref(false)

const sections = computed(() => maintSections(data.value?.tasks ?? []))
const yearOptions = computed(() => {
  if (!data.value) return []
  const set = new Set([...data.value.years.map(y => y.year), data.value.current_year, data.value.current_year + 1, data.value.year])
  return [...set].sort((a, b) => b - a)
})
const otherYears = computed(() => (data.value?.years ?? []).filter(y => y.year !== data.value?.year && y.tasks > 0))
const dueHere = computed(() => (data.value?.due ?? []).filter(d => d.year === data.value?.year))
const dueElsewhere = computed(() => (data.value?.due ?? []).filter(d => d.year !== data.value?.year))

type MonthState = 'checked' | 'imported' | 'due' | 'open' | 'future' | 'none'
function monthState(m: number): MonthState {
  const d = data.value
  if (!d) return 'none'
  const r = d.reviews[m]
  if (r) return r.source === 'import' ? 'imported' : 'checked'
  if (dueHere.value.some(x => x.month === m)) return 'due'
  const started = d.year < d.current_year || (d.year === d.current_year && m <= d.current_month)
  if (!started) return 'future'
  return d.tasks.some(t => t.plan[m]) ? 'open' : 'none'
}
const stateTone: Record<MonthState, string> = {
  checked: 'border-green-300 bg-green-50 text-green-800 dark:border-green-800 dark:bg-green-900/30 dark:text-green-300',
  imported: 'border-green-200 bg-green-50/60 text-green-800 dark:border-green-900 dark:bg-green-900/20 dark:text-green-300',
  due: 'border-amber-400 bg-amber-50 text-amber-900 ring-2 ring-amber-300 dark:border-amber-600 dark:bg-amber-900/40 dark:text-amber-200 dark:ring-amber-700',
  open: 'border-slate-200 hover:bg-slate-100 dark:border-slate-700 dark:hover:bg-slate-700',
  future: 'border-dashed border-slate-200 text-slate-400 dark:border-slate-700 dark:text-slate-500',
  none: 'border-slate-200 text-slate-400 dark:border-slate-700 dark:text-slate-500',
}
const stateText: Record<MonthState, string> = { checked: 'ตรวจแล้ว', imported: 'จาก Excel', due: 'รอตรวจ', open: 'ยังไม่ตรวจ', future: 'ยังไม่ถึง', none: 'ไม่มีแผน' }

async function load(year?: number | string) {
  loading.value = true; error.value = ''
  try {
    const d = await api.get<MaintYear>('/admin/maintenance-plan', year ? { year: String(year) } : undefined)
    apply(d)
  } catch (e) { error.value = (e as Error).message }
  finally { loading.value = false }
}
function apply(d: MaintYear) {
  data.value = d
  if (!d.plan) startFrom.value = otherYears.value[0]?.year ?? ''
  clearPlanDraft(); resetHeader()
  router.replace({ query: { ...route.query, year: String(d.year), month: undefined } })
}
function pickYear(event: Event) {
  const select = event.target as HTMLSelectElement
  if (!confirmDiscard()) { select.value = String(data.value?.year ?? ''); return }
  editing.value = false; load(select.value)
}

/* ---------- start a year ---------- */
const startFrom = ref<number | ''>(''), starting = ref(false)
async function start() {
  if (!data.value || starting.value) return
  starting.value = true; error.value = ''
  try {
    apply(await api.post<MaintYear>(`/admin/maintenance-plan/${data.value.year}/start`, { from_year: startFrom.value || null }))
    toast(`เริ่มแผนบำรุงรักษาปี ${data.value?.year} แล้ว`)
  } catch (e) { error.value = (e as Error).message }
  finally { starting.value = false }
}

/* ---------- month check ---------- */
const reviewMonth = ref<number | null>(null)
function openReview(m: number) {
  const s = monthState(m)
  if (s === 'future' || editing.value) return
  reviewMonth.value = m
}
function reviewSaved(d: MaintYear) {
  const m = reviewMonth.value
  reviewMonth.value = null
  apply(d)
  toast(`บันทึกผลตรวจเดือน${maintMonthNames[(m ?? 1) - 1]} ${d.year} แล้ว`)
}

/* ---------- plan edit (P) ---------- */
const editing = ref(false), savingPlan = ref(false)
const planDraft = reactive<Record<number, Record<number, number>>>({})
const planDirty = computed(() => Object.keys(planDraft).length > 0)
function clearPlanDraft() { for (const k of Object.keys(planDraft)) delete planDraft[Number(k)] }
const planOf = (t: MaintTask, m: number) => planDraft[t.id]?.[m] ?? t.plan[m] ?? 0
function setPlan(t: MaintTask, m: number, mask: number) {
  const months = { ...(planDraft[t.id] ?? {}) }
  if ((t.plan[m] ?? 0) === mask) delete months[m]
  else months[m] = mask
  if (Object.keys(months).length) planDraft[t.id] = months
  else delete planDraft[t.id]
}
function togglePlan(t: MaintTask, m: number, w: number) { if (editing.value) setPlan(t, m, toggleWeek(planOf(t, m), w)) }
function fillYear(t: MaintTask, mask: number) { for (let m = 1; m <= 12; m++) setPlan(t, m, mask) }
function confirmDiscard() { return !planDirty.value || window.confirm('มีการแก้ไขแผน (P) ที่ยังไม่บันทึก ต้องการทิ้งการแก้ไขหรือไม่?') }
function toggleEditing() {
  if (editing.value && !confirmDiscard()) return
  if (editing.value) clearPlanDraft()
  editing.value = !editing.value
}
async function savePlan() {
  if (!data.value || !planDirty.value || savingPlan.value) return
  savingPlan.value = true; error.value = ''
  try {
    apply(await api.post<MaintYear>(`/admin/maintenance-plan/${data.value.year}/plan`, { plan: { ...planDraft } }))
    editing.value = false
    toast('บันทึกแผน (P) แล้ว')
  } catch (e) { error.value = (e as Error).message }
  finally { savingPlan.value = false }
}

/* ---------- header / sign-off block ---------- */
const header = reactive({ team: '', update_note: '', notes: '', prepared_by: '', prepared_on: '', reviewed_by: '', reviewed_on: '', approved_by: '', approved_on: '' })
const headerErrors = ref<Record<string, string>>({}), savingHeader = ref(false)
function resetHeader() {
  const p = data.value?.plan
  for (const k of Object.keys(header) as (keyof typeof header)[]) header[k] = (p?.[k] as string | null) ?? ''
  headerErrors.value = {}
}
const headerDirty = computed(() => {
  const p = data.value?.plan
  return !!p && (Object.keys(header) as (keyof typeof header)[]).some(k => ((p[k] as string | null) ?? '') !== header[k].trim())
})
async function saveHeader() {
  if (!data.value || savingHeader.value) return
  savingHeader.value = true; headerErrors.value = {}
  try {
    const keep = { ...planDraft }
    apply(await api.put<MaintYear>(`/admin/maintenance-plan/${data.value.year}`, { ...header }))
    Object.assign(planDraft, keep)
    toast('บันทึกข้อมูลแบบฟอร์มแล้ว')
  } catch (e) {
    headerErrors.value = e instanceof ApiError && Object.keys(e.errors).length ? e.errors : { _: (e as Error).message }
  } finally { savingHeader.value = false }
}

/* ---------- tasks ---------- */
const taskForm = reactive({ id: 0, section: '', task: '', frequency: '', responsible: '' })
const taskOpen = ref(false), taskBusy = ref(false), taskErrors = ref<Record<string, string>>({})
const sectionNames = computed(() => [...new Set((data.value?.tasks ?? []).map(t => t.section))])
const hasActual = (t: MaintTask) => Object.values(t.actual).some(Boolean)
const editingTask = computed(() => data.value?.tasks.find(t => t.id === taskForm.id) ?? null)
function openTask(t?: MaintTask, section?: string) {
  if (t && planDraft[t.id]) { error.value = 'บันทึกหรือยกเลิกการแก้ไขแผนของหัวข้อนี้ก่อน'; return }
  Object.assign(taskForm, { id: t?.id ?? 0, section: t?.section ?? section ?? sectionNames.value[sectionNames.value.length - 1] ?? '', task: t?.task ?? '', frequency: t?.frequency ?? '', responsible: t?.responsible ?? 'เจ้าหน้าที่ IT' })
  taskErrors.value = {}; taskOpen.value = true
}
function keepDraftApply(d: MaintYear) {
  const keep = { ...planDraft }
  apply(d)
  for (const [k, v] of Object.entries(keep)) if (d.tasks.some(t => t.id === Number(k))) planDraft[Number(k)] = v
}
async function saveTask() {
  if (!data.value || taskBusy.value) return
  taskBusy.value = true; taskErrors.value = {}
  try {
    const body = { section: taskForm.section, task: taskForm.task, frequency: taskForm.frequency, responsible: taskForm.responsible }
    keepDraftApply(taskForm.id ? await api.put<MaintYear>(`/admin/maintenance-plan/tasks/${taskForm.id}`, body) : await api.post<MaintYear>(`/admin/maintenance-plan/${data.value.year}/tasks`, body))
    toast(taskForm.id ? 'แก้ไขหัวข้อแล้ว' : 'เพิ่มหัวข้อแล้ว (แผนทุกสัปดาห์ทั้งปี แก้ได้ในโหมดแก้ไขแผน)')
    taskOpen.value = false
  } catch (e) {
    taskErrors.value = e instanceof ApiError && Object.keys(e.errors).length ? e.errors : { _: (e as Error).message }
  } finally { taskBusy.value = false }
}
async function deleteTask() {
  const t = editingTask.value
  if (!t || taskBusy.value || !window.confirm(`ลบหัวข้อ “${t.task.split('\n')[0]}” ออกจากแผนปี ${data.value?.year}?`)) return
  taskBusy.value = true
  try { keepDraftApply(await api.del<MaintYear>(`/admin/maintenance-plan/tasks/${t.id}`)); taskOpen.value = false; toast('ลบหัวข้อแล้ว') }
  catch (e) { taskErrors.value = { _: (e as Error).message } }
  finally { taskBusy.value = false }
}

/* ---------- print ---------- */
const printRef = ref<InstanceType<typeof MaintenancePlanPrint> | null>(null)
async function print() {
  if (!data.value?.plan || printing.value || planDirty.value) return
  printing.value = true; error.value = ''
  try { await nextTick(); await printRef.value?.prepare(); window.print() }
  catch (e) { error.value = (e as Error).message }
  finally { printing.value = false }
}

const beforeUnload = (e: BeforeUnloadEvent) => { if (planDirty.value || headerDirty.value) { e.preventDefault(); e.returnValue = '' } }
onBeforeRouteLeave(() => confirmDiscard())
onMounted(async () => {
  window.addEventListener('beforeunload', beforeUnload)
  const m = Number(route.query.month)
  await load(typeof route.query.year === 'string' ? route.query.year : undefined)
  if (m >= 1 && m <= 12 && data.value?.plan) openReview(m)
})
onBeforeUnmount(() => window.removeEventListener('beforeunload', beforeUnload))
</script>

<template>
  <div class="no-print">
    <RouterLink :to="{ name: 'documents' }" class="text-sm text-brand-700 dark:text-brand-300">← เอกสารฝ่าย IT</RouterLink>
    <div class="mt-2 flex flex-wrap items-start gap-3">
      <div class="min-w-0 flex-1">
        <p class="font-mono text-xs font-semibold text-brand-700 dark:text-brand-300">FM-IT-006</p>
        <h1 class="text-2xl font-bold">แผนงานบำรุงรักษาเครื่องคอมพิวเตอร์ และการสำรองข้อมูล</h1>
        <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">หนึ่งแผนต่อปี ทุกสิ้นเดือนระบบจะเด้งหน้าต่างให้ตรวจและทำเครื่องหมายงานที่ทำจริง (A) ตามแผน (P)</p>
      </div>
      <div v-if="data?.plan" class="flex flex-wrap gap-2">
        <button class="btn-secondary" :disabled="savingPlan" @click="toggleEditing"><Icon :name="editing ? 'x' : 'edit'" :size="16" /> {{ editing ? 'เลิกแก้ไขแผน' : 'แก้ไขแผน / หัวข้อ' }}</button>
        <button class="btn-primary" :disabled="printing || planDirty" :title="planDirty ? 'บันทึกแผนก่อนพิมพ์' : ''" @click="print"><Icon name="printer" :size="16" /> {{ printing ? 'กำลังเตรียม...' : `พิมพ์แผนปี ${data.year}` }}</button>
      </div>
    </div>

    <p v-if="error" role="alert" class="mt-4 rounded-xl bg-red-50 dark:bg-red-900/40 p-4 text-red-700 dark:text-red-300">{{ error }}</p>
    <p v-if="loading && !data" class="mt-6 text-slate-500">กำลังโหลด...</p>

    <template v-if="data">
      <div class="mt-5 flex flex-wrap items-center gap-3">
        <label class="flex items-center gap-2 text-sm font-medium">ปี พ.ศ.
          <select class="input w-28" :value="data.year" :disabled="loading" aria-label="ปี พ.ศ." @change="pickYear">
            <option v-for="y in yearOptions" :key="y" :value="y">{{ y }}</option>
          </select>
        </label>
        <span v-if="data.plan" class="text-sm text-slate-500 dark:text-slate-400">{{ data.tasks.length }} หัวข้อ · ทีมดำเนินงาน {{ data.plan.team }}<template v-if="data.plan.update_note"> · {{ data.plan.update_note }}</template></span>
      </div>

      <div v-for="d in dueElsewhere" :key="`${d.year}-${d.month}`" class="mt-3 flex flex-wrap items-center gap-2 rounded-xl bg-amber-50 p-3 text-sm text-amber-900 dark:bg-amber-900/30 dark:text-amber-200">
        <Icon name="alert" :size="18" /> เดือน{{ maintMonthNames[d.month - 1] }} {{ d.year }} ยังไม่ได้ตรวจ
        <button class="btn-secondary ml-auto px-3 py-1.5 text-xs" @click="load(d.year)">ไปปี {{ d.year }}</button>
      </div>

      <section v-if="!data.plan" class="card mt-4 p-5">
        <h2 class="font-semibold">ยังไม่มีแผนบำรุงรักษาปี {{ data.year }}</h2>
        <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">เริ่มแผนปีนี้โดยคัดลอกหัวข้อและแผน (P) จากปีก่อน หรือใช้หัวข้อมาตรฐาน 10 หัวข้อของ FM-IT-006 (ไม่คัดลอกผลทำจริง)</p>
        <div class="mt-4 flex flex-wrap items-center gap-2">
          <select v-model="startFrom" class="input w-auto" aria-label="แหล่งหัวข้อ">
            <option v-for="y in otherYears" :key="y.year" :value="y.year">คัดลอกจากแผนปี {{ y.year }} ({{ y.tasks }} หัวข้อ)</option>
            <option value="">หัวข้อมาตรฐาน FM-IT-006</option>
          </select>
          <button class="btn-primary" :disabled="starting" @click="start"><Icon name="plus" :size="16" /> {{ starting ? 'กำลังสร้าง...' : `เริ่มแผนปี ${data.year}` }}</button>
        </div>
      </section>

      <template v-else>
        <div class="mt-4 grid grid-cols-4 gap-2 sm:grid-cols-6 lg:grid-cols-12" role="group" aria-label="ตรวจประจำเดือน">
          <button v-for="(m, k) in maintMonths" :key="m" type="button" :disabled="monthState(k + 1) === 'future' || editing"
            :class="['rounded-xl border px-1 py-2 text-center text-sm transition disabled:cursor-not-allowed', stateTone[monthState(k + 1)]]"
            :title="data.reviews[k + 1]?.checker ? `ผู้ตรวจ ${data.reviews[k + 1]?.checker} · ${fmtFormDate(data.reviews[k + 1]?.checked_on)}` : ''"
            :aria-label="`ตรวจเดือน${maintMonthNames[k]}: ${stateText[monthState(k + 1)]}`" @click="openReview(k + 1)">
            <span class="block font-semibold">{{ m }}</span>
            <span class="block text-xs opacity-80">{{ monthState(k + 1) === 'checked' || monthState(k + 1) === 'imported' ? '✓ ' : '' }}{{ stateText[monthState(k + 1)] }}</span>
          </button>
        </div>
        <div v-if="dueHere.length" class="mt-3 flex flex-wrap items-center gap-2 rounded-xl bg-amber-50 p-3 text-sm text-amber-900 dark:bg-amber-900/30 dark:text-amber-200">
          <Icon name="calendar" :size="18" /> ถึงรอบตรวจเดือน{{ dueHere.map(d => maintMonthNames[d.month - 1]).join(', ') }} แล้ว
          <button class="btn-primary ml-auto px-3 py-1.5 text-xs" :disabled="editing" @click="openReview(dueHere[0].month)">ตรวจเดือน{{ maintMonthNames[dueHere[0].month - 1] }}</button>
        </div>
        <p class="mt-2 text-xs text-slate-500 dark:text-slate-400">กดเดือนเพื่อเปิดหน้าต่างตรวจ (ตรวจย้อนหลังหรือแก้ไขผลได้) · หน้าต่างจะเด้งเองตั้งแต่ 3 วันสุดท้ายของเดือน</p>

        <div v-if="editing" class="mt-4 flex flex-wrap items-center gap-2 rounded-xl border border-brand-200 bg-brand-50 p-3 text-sm dark:border-brand-800 dark:bg-brand-900/30">
          <span>โหมดแก้ไขแผน: กดช่อง <b>P</b> เพื่อเปิด/ปิดแผนของสัปดาห์นั้น · แก้ไขหรือเพิ่มหัวข้อได้</span>
          <span class="flex-1" />
          <button class="btn-secondary px-3 py-1.5 text-xs" @click="openTask()"><Icon name="plus" :size="14" /> เพิ่มหัวข้อ</button>
          <button v-if="planDirty" class="btn-ghost px-3 py-1.5 text-xs" :disabled="savingPlan" @click="clearPlanDraft">ยกเลิกการแก้ไข</button>
          <button class="btn-primary px-3 py-1.5 text-xs" :disabled="!planDirty || savingPlan" @click="savePlan">{{ savingPlan ? 'กำลังบันทึก...' : 'บันทึกแผน (P)' }}</button>
        </div>

        <div class="table-wrap mt-3">
          <table class="w-full border-collapse text-sm plan-grid">
            <thead>
              <tr class="bg-slate-100 dark:bg-slate-900/60">
                <th rowspan="2" class="sticky left-0 z-10 min-w-64 bg-slate-100 px-3 py-2 text-left dark:bg-slate-900">หัวข้อการดำเนินงาน</th>
                <th v-for="(m, k) in maintMonths" :key="m" colspan="4" class="month-start px-0.5 py-1 text-center text-xs">
                  <button type="button" class="w-full rounded hover:bg-white/70 disabled:cursor-default dark:hover:bg-slate-700" :disabled="monthState(k + 1) === 'future' || editing" @click="openReview(k + 1)">{{ m }}</button>
                </th>
                <th rowspan="2" class="px-2 text-xs">ความถี่</th>
                <th rowspan="2" class="px-2 text-xs">ผู้รับผิดชอบ</th>
              </tr>
              <tr class="bg-slate-100 dark:bg-slate-900/60">
                <template v-for="m in 12" :key="m"><th v-for="w in 4" :key="w" :class="['w-3 text-[9px] font-normal text-slate-500', { 'month-start': w === 1 }]">{{ w }}</th></template>
              </tr>
            </thead>
            <tbody v-for="(s, si) in sections" :key="si">
              <tr><td :colspan="51" class="sticky left-0 bg-white px-3 pt-3 pb-1 font-semibold text-red-700 dark:bg-slate-800 dark:text-red-400">{{ si + 1 }}. {{ s.title }}
                <button v-if="editing" class="btn-ghost ml-2 px-2 py-0.5 text-xs font-normal" @click="openTask(undefined, s.title)">+ หัวข้อในหมวดนี้</button></td></tr>
              <template v-for="t in s.tasks" :key="t.id">
                <tr class="row-p">
                  <td rowspan="2" class="sticky left-0 z-10 border-b border-slate-200 bg-white px-3 py-1 align-middle dark:border-slate-700 dark:bg-slate-800">
                    <div class="flex items-start gap-1">
                      <span class="flex-1 whitespace-pre-line text-[13px] leading-snug">{{ t.task }}</span>
                      <button v-if="editing" class="btn-ghost p-1" :aria-label="`แก้ไขหัวข้อ ${t.task.split('\n')[0]}`" @click="openTask(t)"><Icon name="edit" :size="14" /></button>
                    </div>
                    <div v-if="editing" class="mt-1 flex gap-1 text-[11px]">
                      <button class="rounded border border-slate-300 px-1.5 hover:bg-slate-100 dark:border-slate-600 dark:hover:bg-slate-700" @click="fillYear(t, 15)">P ทุกสัปดาห์ทั้งปี</button>
                      <button class="rounded border border-slate-300 px-1.5 hover:bg-slate-100 dark:border-slate-600 dark:hover:bg-slate-700" @click="fillYear(t, 0)">ล้าง P ทั้งปี</button>
                    </div>
                  </td>
                  <template v-for="m in 12" :key="m">
                    <td v-for="w in 4" :key="w" :class="['cell p-0', { 'month-start': w === 1 }]">
                      <button v-if="editing" type="button" :aria-pressed="hasWeek(planOf(t, m), w - 1)" :aria-label="`P ${maintMonths[m - 1]} สัปดาห์ ${w}`"
                        :class="['block h-4 w-full', hasWeek(planOf(t, m), w - 1) ? 'bg-indigo-800 dark:bg-indigo-500' : 'bg-transparent hover:bg-indigo-100 dark:hover:bg-indigo-900/50', planDraft[t.id]?.[m] !== undefined ? 'outline outline-1 outline-amber-500' : '']"
                        @click="togglePlan(t, m, w - 1)" />
                      <span v-else :class="['block h-4', hasWeek(t.plan[m], w - 1) ? 'bg-indigo-800 dark:bg-indigo-500' : '']" />
                    </td>
                  </template>
                  <td rowspan="2" class="border-b border-slate-200 px-2 text-center text-xs dark:border-slate-700">{{ t.frequency || '—' }}</td>
                  <td rowspan="2" class="border-b border-slate-200 px-2 text-center text-xs dark:border-slate-700">{{ t.responsible || '—' }}</td>
                </tr>
                <tr class="row-a">
                  <template v-for="m in 12" :key="m">
                    <td v-for="w in 4" :key="w" :class="['cell border-b border-slate-200 p-0 dark:border-slate-700', { 'month-start': w === 1 }]"><span :class="['block h-4', hasWeek(t.actual[m], w - 1) ? 'maint-done' : '']" /></td>
                  </template>
                </tr>
              </template>
            </tbody>
          </table>
        </div>
        <p class="mt-2 flex flex-wrap items-center gap-3 text-xs text-slate-500 dark:text-slate-400">
          <span><span class="inline-block h-3 w-5 bg-indigo-800 align-middle dark:bg-indigo-500" /> P : Plan (แผนการทำ)</span>
          <span><span class="maint-done inline-block h-3 w-5 align-middle" /> A : Actual (ทำจริง)</span>
          <span>สัปดาห์ 1 วันที่ 1–7, 2 วันที่ 8–14, 3 วันที่ 15–21, 4 วันที่ 22–31</span>
        </p>

        <details class="card mt-5 p-4" :open="editing">
          <summary class="cursor-pointer font-semibold">ข้อมูลหัว / ท้ายแบบฟอร์ม (ทีมดำเนินงาน · Update · หมายเหตุ · ผู้จัดทำ / ผู้ทบทวน / ผู้อนุมัติ)</summary>
          <form class="mt-3 space-y-3" @submit.prevent="saveHeader">
            <div class="grid gap-3 sm:grid-cols-2">
              <label class="block"><span class="label">ทีมดำเนินงาน *</span><input v-model="header.team" maxlength="150" class="input" :class="{ 'input-error': headerErrors.team }" />
                <span v-if="headerErrors.team" class="mt-1 block text-sm text-red-600">{{ headerErrors.team }}</span></label>
              <label class="block"><span class="label">Update / Rev. (มุมขวาบน)</span><input v-model="header.update_note" maxlength="100" class="input" placeholder="Update : 05/10/2569, Rev. 00" /></label>
            </div>
            <label class="block"><span class="label">หมายเหตุ</span><textarea v-model="header.notes" maxlength="1000" rows="2" class="input" /></label>
            <div class="grid gap-3 sm:grid-cols-3">
              <div v-for="s in ([['prepared', 'ผู้จัดทำ'], ['reviewed', 'ผู้ทบทวน'], ['approved', 'ผู้อนุมัติ']] as const)" :key="s[0]" class="space-y-2">
                <label class="block"><span class="label">{{ s[1] }}</span><input v-model="header[`${s[0]}_by`]" maxlength="100" class="input" list="maint-names" /></label>
                <label class="block"><span class="label">วันที่</span><input v-model="header[`${s[0]}_on`]" type="date" class="input" :class="{ 'input-error': headerErrors[`${s[0]}_on`] }" /></label>
              </div>
            </div>
            <datalist id="maint-names"><option v-for="n in data.names" :key="n" :value="n" /></datalist>
            <p class="text-xs text-slate-500 dark:text-slate-400">ชื่อเป็นข้อความที่พิมพ์ลงแบบฟอร์ม ไม่ใช่ลายเซ็นหรือการอนุมัติในระบบ<template v-if="data.plan.updated_by_name"> · แก้ไขล่าสุดโดย {{ data.plan.updated_by_name }} {{ fmtDateTime(data.plan.updated_at) }}</template><template v-if="data.plan.source_note"> · {{ data.plan.source_note }}</template></p>
            <p v-if="headerErrors._" role="alert" class="rounded-xl bg-red-50 dark:bg-red-900/40 p-3 text-sm text-red-700 dark:text-red-300">{{ headerErrors._ }}</p>
            <div class="flex justify-end gap-2">
              <button v-if="headerDirty" type="button" class="btn-ghost" @click="resetHeader">ยกเลิก</button>
              <button class="btn-primary" :disabled="!headerDirty || savingHeader">{{ savingHeader ? 'กำลังบันทึก...' : 'บันทึก' }}</button>
            </div>
          </form>
        </details>
      </template>
    </template>
  </div>

  <Modal v-if="taskOpen" :title="taskForm.id ? 'แก้ไขหัวข้อการดำเนินงาน' : `เพิ่มหัวข้อในแผนปี ${data?.year}`" @close="taskOpen = false">
    <form class="space-y-3" @submit.prevent="saveTask">
      <label class="block"><span class="label">หัวข้อหลัก (หมวด) *</span><input v-model="taskForm.section" maxlength="150" class="input" list="maint-sections" :class="{ 'input-error': taskErrors.section }" />
        <span v-if="taskErrors.section" class="mt-1 block text-sm text-red-600">{{ taskErrors.section }}</span></label>
      <datalist id="maint-sections"><option v-for="s in sectionNames" :key="s" :value="s" /></datalist>
      <label class="block"><span class="label">หัวข้อการดำเนินงาน *</span><textarea v-model="taskForm.task" maxlength="300" rows="3" class="input" :class="{ 'input-error': taskErrors.task }" placeholder="เช่น 4) ตรวจสอบ ..." />
        <span class="mt-1 block text-xs text-slate-500 dark:text-slate-400">ขึ้นบรรทัดใหม่ได้ บรรทัดที่สองจะพิมพ์บนแถว A เหมือนต้นฉบับ</span>
        <span v-if="taskErrors.task" class="mt-1 block text-sm text-red-600">{{ taskErrors.task }}</span></label>
      <div class="grid gap-3 sm:grid-cols-2">
        <label class="block"><span class="label">ความถี่</span><input v-model="taskForm.frequency" maxlength="50" class="input" list="maint-freq" /></label>
        <label class="block"><span class="label">ผู้รับผิดชอบ</span><input v-model="taskForm.responsible" maxlength="100" class="input" /></label>
      </div>
      <datalist id="maint-freq"><option value="เมื่อพบปัญหา" /><option value="1 ครั้ง/สัปดาห์" /><option value="2 ครั้ง/เดือน" /><option value="1 ครั้ง/เดือน" /></datalist>
      <p v-if="taskErrors._" role="alert" class="rounded-xl bg-red-50 dark:bg-red-900/40 p-3 text-sm text-red-700 dark:text-red-300">{{ taskErrors._ }}</p>
      <div class="flex flex-wrap items-center gap-2 pt-2">
        <button v-if="taskForm.id" type="button" class="btn-danger" :disabled="taskBusy || (!!editingTask && hasActual(editingTask))" :title="editingTask && hasActual(editingTask) ? 'มีผลทำจริง (A) แล้ว ลบไม่ได้' : ''" @click="deleteTask"><Icon name="trash" :size="16" /> ลบ</button>
        <span v-if="editingTask && hasActual(editingTask)" class="text-xs text-slate-500 dark:text-slate-400">มีผลทำจริงแล้ว ลบไม่ได้</span>
        <span class="flex-1" />
        <button type="button" class="btn-secondary" @click="taskOpen = false">ยกเลิก</button>
        <button class="btn-primary" :disabled="taskBusy">{{ taskBusy ? 'กำลังบันทึก...' : 'บันทึก' }}</button>
      </div>
    </form>
  </Modal>

  <MaintenanceReview v-if="data && reviewMonth" :key="`${data.year}-${reviewMonth}`" :year="data.year" :month="reviewMonth" @close="reviewMonth = null" @saved="reviewSaved" />
  <MaintenancePlanPrint v-if="data?.plan" ref="printRef" :data="data" />
</template>

<style scoped>
.plan-grid .month-start{border-left:1px solid rgb(148 163 184 / .6)}
.plan-grid .cell{min-width:.75rem}
.plan-grid .row-p .cell span,.plan-grid .row-p .cell button{margin-top:2px}
.plan-grid .row-a .cell span{margin-bottom:2px}
.maint-done{background-color:#fde047;background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='8' height='8'%3E%3Cpath d='M0 0L8 8M8 0L0 8' stroke='%23000' stroke-width='.8' stroke-opacity='.4'/%3E%3C/svg%3E");background-size:6px 6px}
</style>
