<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { api, ApiError, type Employee } from '@/api'
import Modal from '@/components/Modal.vue'
import SignatureImage from '@/components/SignatureImage.vue'
import SignaturePad from '@/components/SignaturePad.vue'
import { toast } from '@/store'
import { fmtDateTime } from '@/format'

interface CompanyRow { id: number; code: string; name: string; name_en: string | null; is_active: number; shown: boolean; logo_version: string | null; synced_at: string | null }
interface SignatureMap { signatures: Record<number,string>; sources: Record<number,'epro'|'manual'> }

const employees = ref<Employee[]>([])
// Signatures are stored in IT Hub (copied from E-Procurement or set here), keyed by employee membership id.
const signatures = ref<Record<number,string>>({})
const sources = ref<Record<number,'epro'|'manual'>>({})
const signaturesLoading = ref(true)
const signatureLoadError = ref('')
const memberIds = (employee: Employee) => employee.member_ids || [employee.id]
const signatureOf = (employee: Employee) => memberIds(employee).map(id => signatures.value[id]).find(Boolean) || null
const sourceOf = (employee: Employee) => memberIds(employee).map(id => sources.value[id]).find(Boolean) || null
const signedCount = computed(() => filtered.value.filter(signatureOf).length)
const companyRows = ref<CompanyRow[]>([])
const shownCompanies = computed(() => companyRows.value.filter(c => c.shown))
const logoUrl = (c: CompanyRow) => c.logo_version ? `${import.meta.env.BASE_URL}api/companies/${c.id}/logo?v=${c.logo_version}` : null
const loading = ref(true)
const busy = ref(false)
const error = ref('')
const query = ref('')
const company = ref('')
const onlyApprovers = ref(false)
const editing = ref<Employee | 'new' | null>(null)
const errors = ref<Record<string,string>>({})
const initial = () => ({ full_name:'', email:'', phone:'', company:'', department:'', position:'', is_active:true, can_approve:false })
const form = reactive(initial())
const companyNames = (employee: Employee) => employee.companies || [employee.company]
const companies = computed(() => [...new Set(employees.value.flatMap(companyNames))])
const filtered = computed(() => employees.value.filter(e => (!company.value || companyNames(e).includes(company.value)) && (!onlyApprovers.value || e.can_approve) && `${e.full_name} ${e.email || ''} ${e.department || ''} ${e.position || ''}`.toLowerCase().includes(query.value.toLowerCase())))
const grouped = computed(() => editing.value !== null && editing.value !== 'new' && (editing.value.member_ids?.length || 1) > 1)
async function load() {
  loading.value = true
  error.value = ''
  try { employees.value = await api.get<Employee[]>('/admin/employees') }
  catch(e) { error.value = (e as Error).message }
  finally { loading.value = false }
}
load()
function applySignatures(res: SignatureMap) {
  signatures.value = res.signatures
  sources.value = res.sources
}
async function loadSignatures() {
  signaturesLoading.value = true
  signatureLoadError.value = ''
  try { applySignatures(await api.get<SignatureMap>('/admin/employees/signatures')) }
  catch(e) { signatureLoadError.value = (e as Error).message }
  finally { signaturesLoading.value = false }
}
loadSignatures()
async function loadCompanies() {
  try { companyRows.value = await api.get<CompanyRow[]>('/admin/companies') } catch { /* card stays empty */ }
}
loadCompanies()
const formSigMode = ref<'keep' | 'draw' | 'upload'>('keep')
const formSigData = ref('')
const formSigReading = ref(false)
let formSigVersion = 0
watch(formSigMode, () => { formSigVersion++; formSigData.value = ''; formSigReading.value = false })
function open(employee: Employee | 'new') {
  editing.value = employee
  errors.value = {}
  formSigVersion++
  formSigMode.value = 'keep'
  formSigData.value = ''
  Object.assign(form, employee === 'new' ? initial() : { ...employee, email:employee.email || '', phone:employee.phone || '', department:employee.department || '', position:employee.position || '', is_active:!!employee.is_active, can_approve:!!employee.can_approve })
}
async function save() {
  if (busy.value) return
  busy.value = true
  errors.value = {}
  try {
    const payload = { ...form, ...(formSigMode.value !== 'keep' && formSigData.value ? { signature_data: formSigData.value } : {}) }
    employees.value = editing.value === 'new' ? await api.post<Employee[]>('/admin/employees', payload) : await api.put<Employee[]>(`/admin/employees/${(editing.value as Employee).id}`, { ...payload, apply_to_matching: grouped.value })
    if (payload.signature_data) loadSignatures()
    editing.value = null
    toast('บันทึกข้อมูลพนักงานแล้ว')
  } catch(e) { if (e instanceof ApiError) errors.value = e.errors; toast((e as Error).message, 'error') }
  finally { busy.value = false }
}
const deleting = ref<Employee | null>(null)
const deleteError = ref('')
async function deleteEmployee() {
  const employee = deleting.value
  if (!employee || busy.value) return
  busy.value = true
  deleteError.value = ''
  try {
    employees.value = await api.del<Employee[]>(`/admin/employees/${employee.id}`, { member_ids: memberIds(employee) })
    if (company.value && !companies.value.includes(company.value)) company.value = ''
    deleting.value = null
    loadSignatures()
    toast('ลบพนักงานออกจาก IT Hub แล้ว')
  } catch (e) {
    deleteError.value = (e as Error).message
  } finally {
    busy.value = false
  }
}

async function sync() {
  if (busy.value) return
  busy.value = true
  try {
    const res = await api.post<{count:number;signature_count:number;company_count:number;employees:Employee[]}>('/admin/employees/sync')
    employees.value = res.employees
    error.value = ''
    loadSignatures()
    loadCompanies()
    toast(`คัดลอกจาก E-Procurement แล้ว: พนักงาน ${res.count} รายการ · ลายเซ็น ${res.signature_count} คน · บริษัท ${res.company_count} แห่ง`)
  } catch(e) { toast((e as Error).message, 'error') }
  finally { busy.value = false }
}

// ---------- ลายเซ็นของพนักงาน (เก็บใน IT Hub) ----------
const signing = ref<Employee | null>(null)
const signatureMode = ref<'draw' | 'upload'>('draw')
const signatureData = ref('')
const signatureError = ref('')
const signatureBusy = ref(false)
const signatureReading = ref(false)
let signatureReadVersion = 0
watch(signatureMode, () => { signatureReadVersion++; signatureData.value = ''; signatureError.value = ''; signatureReading.value = false })
function openSignature(employee: Employee) {
  signatureReadVersion++
  signing.value = employee
  signatureMode.value = 'draw'
  signatureData.value = ''
  signatureError.value = ''
  signatureReading.value = false
}
function closeSignature() {
  if (signatureBusy.value) return
  signatureReadVersion++
  signing.value = null
  signatureData.value = ''
}
/** Scale an uploaded image onto a white 600×200 PNG, the same format as a drawn signature. */
async function signatureFromFile(file: File): Promise<string> {
  if (!['image/png','image/jpeg','image/webp'].includes(file.type) || file.size > 8*1024*1024) throw new Error('เลือกไฟล์ PNG, JPG หรือ WebP ขนาดไม่เกิน 8 MB')
  const bitmap = await createImageBitmap(file)
  const canvas = document.createElement('canvas')
  canvas.width = 600; canvas.height = 200
  const context = canvas.getContext('2d')!
  context.fillStyle = '#ffffff'; context.fillRect(0,0,600,200)
  const scale = Math.min(560/bitmap.width,160/bitmap.height)
  const width = bitmap.width*scale, height = bitmap.height*scale
  context.drawImage(bitmap,(600-width)/2,(200-height)/2,width,height)
  bitmap.close()
  const png = canvas.toDataURL('image/png')
  if (png.length > 180000) throw new Error('รูปมีขนาดใหญ่เกินไป กรุณาครอปเฉพาะลายเซ็นแล้วเลือกใหม่')
  return png
}
async function uploadFormSignature(event: Event) {
  const file = (event.target as HTMLInputElement).files?.[0]
  if (!file) return
  formSigData.value = ''
  delete errors.value.signature_data
  const version = ++formSigVersion
  formSigReading.value = true
  try { const png = await signatureFromFile(file); if (version === formSigVersion) formSigData.value = png }
  catch(e) { if (version === formSigVersion) errors.value = { ...errors.value, signature_data: e instanceof Error ? e.message : 'อ่านรูปไม่สำเร็จ' } }
  finally { if (version === formSigVersion) formSigReading.value = false }
}
function manageSignature(employee: Employee) {
  editing.value = null
  openSignature(employee)
}
async function uploadSignature(event: Event) {
  const file = (event.target as HTMLInputElement).files?.[0]
  if (!file) return
  signatureData.value = ''
  signatureError.value = ''
  const version = ++signatureReadVersion
  signatureReading.value = true
  try {
    const png = await signatureFromFile(file)
    if (version !== signatureReadVersion) return
    signatureData.value = png
  } catch(e) { if (version === signatureReadVersion) signatureError.value = e instanceof Error ? e.message : 'อ่านรูปไม่สำเร็จ กรุณาเลือกไฟล์ใหม่' }
  finally { if (version === signatureReadVersion) signatureReading.value = false }
}
async function signatureAction(action: 'set' | 'remove' | 'reset') {
  if (!signing.value || signatureBusy.value) return
  signatureBusy.value = true
  signatureError.value = ''
  try {
    const path = `/admin/employees/${signing.value.id}/signature`
    applySignatures(action === 'set' ? await api.put<SignatureMap>(path, { signature_data: signatureData.value })
      : action === 'remove' ? await api.del<SignatureMap>(path) : await api.post<SignatureMap>(`${path}/reset`))
    toast(action === 'set' ? 'บันทึกลายเซ็นแล้ว' : action === 'remove' ? 'ลบลายเซ็นแล้ว' : 'กลับไปใช้ลายเซ็นตาม E-Procurement แล้ว')
    signing.value = null
    signatureData.value = ''
  } catch(e) { signatureError.value = e instanceof ApiError ? (Object.values(e.errors)[0] || e.message) : (e as Error).message }
  finally { signatureBusy.value = false }
}
</script>

<template>
  <div class="flex flex-wrap items-center justify-between gap-3"><h1 class="text-2xl font-bold">ข้อมูลพนักงาน</h1><div class="flex gap-2"><button class="btn-secondary" :disabled="busy" @click="sync">{{ busy ? 'กำลังดำเนินการ...' : 'ดึงข้อมูล E-Procurement' }}</button><button class="btn-primary" :disabled="busy" @click="open('new')">เพิ่มพนักงาน</button></div></div>
  <p class="mt-3 text-sm text-slate-500 dark:text-slate-400">พนักงานคนเดียวกันที่มีข้อมูลตรงกันจะแสดงรวมเป็นรายการเดียว พร้อมบริษัทที่สังกัด ผู้ที่เปิดสิทธิ์ “ผู้อนุมัติ” และมี E-mail จะปรากฏในแบบฟอร์ม FM-IT-010</p>
  <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">ข้อมูลพนักงาน ลายเซ็น บริษัท และโลโก้เก็บไว้ใน IT Hub — ใช้งานได้แม้ E-Procurement ปิดอยู่ ปุ่ม “ดึงข้อมูล E-Procurement” คัดลอกข้อมูลล่าสุดมาอัปเดต โดยคงสิทธิ์ผู้อนุมัติ ลายเซ็นที่ตั้งใน IT Hub และพนักงานที่เพิ่มเองไว้</p>
  <div class="my-5 flex flex-wrap gap-3"><input v-model="query" class="input max-w-sm" placeholder="ค้นหาชื่อ อีเมล แผนก ตำแหน่ง" aria-label="ค้นหาพนักงาน" /><select v-model="company" class="input max-w-sm" aria-label="กรองบริษัท"><option value="">ทุกบริษัท</option><option v-for="c in companies" :key="c">{{ c }}</option></select><label class="flex items-center gap-2 text-sm"><input v-model="onlyApprovers" type="checkbox" /> เฉพาะผู้อนุมัติ</label></div>
  <p v-if="signatureLoadError" class="mb-4 text-sm text-amber-700 dark:text-amber-300">แสดงลายเซ็นไม่ได้: {{ signatureLoadError }} <button class="underline" @click="loadSignatures">ลองใหม่</button></p>
  <p v-if="error" class="mb-4 text-red-700 dark:text-red-300">{{ error }} <button class="underline" @click="load">ลองใหม่</button></p>
  <p v-if="loading">กำลังโหลด...</p>
  <section v-else class="card overflow-hidden"><div class="table-wrap"><table class="table"><thead><tr><th>ชื่อ-นามสกุล / ตำแหน่ง</th><th>บริษัท / แผนก</th><th>ติดต่อ</th><th>ลายเซ็น</th><th>สถานะ</th><th>ที่มา</th><th /></tr></thead><tbody>
    <tr v-for="employee in filtered" :key="employee.id"><td><p class="font-medium">{{ employee.full_name }}</p><p class="text-xs text-slate-500 dark:text-slate-400">{{ employee.position || '—' }}</p></td><td><p v-for="name in companyNames(employee)" :key="name">{{ name }}</p><p class="text-xs text-slate-500 dark:text-slate-400">{{ employee.department || '—' }}</p></td><td><p>{{ employee.email || '—' }}</p><p class="text-xs text-slate-500 dark:text-slate-400">{{ employee.phone }}</p></td>
      <td><button type="button" class="group block text-left" :disabled="signaturesLoading" :aria-label="`ลายเซ็น ${employee.full_name}`" @click="openSignature(employee)"><div v-if="signatureOf(employee)" class="flex h-10 w-28 items-center justify-center rounded border border-slate-200 bg-white p-0.5 group-hover:border-brand-400 dark:border-slate-600"><SignatureImage :src="signatureOf(employee)!" :alt="`ลายเซ็น ${employee.full_name}`" class="max-h-full max-w-full object-contain" /></div><p v-else class="text-xs text-slate-400 group-hover:text-brand-600">{{ signaturesLoading ? 'กำลังโหลด...' : '+ เพิ่มลายเซ็น' }}</p><p v-if="sourceOf(employee) === 'manual'" class="mt-0.5 text-[11px] text-brand-700 dark:text-brand-300">ตั้งใน IT Hub</p></button></td>
      <td><p :class="employee.is_active ? 'text-green-700 dark:text-green-300' : 'text-slate-400'">{{ employee.is_active ? 'ใช้งาน' : 'ปิดใช้งาน' }}</p><p v-if="employee.can_approve" class="text-xs text-brand-700 dark:text-brand-300">ผู้อนุมัติ</p></td><td class="text-xs text-slate-500 dark:text-slate-400">{{ employee.source_user_id ? 'E-Procurement' : 'เพิ่มเอง' }}<p v-if="employee.synced_at">{{ fmtDateTime(employee.synced_at) }}</p></td><td>
        <div class="flex flex-wrap gap-2">
          <button class="btn-secondary" :disabled="busy" @click="open(employee)">แก้ไข</button>
          <button class="btn-secondary text-red-700 dark:text-red-300" :aria-label="`ลบ ${employee.full_name}`" :disabled="busy" @click="deleteError = ''; deleting = employee">ลบ</button>
        </div>
      </td></tr>
    <tr v-if="!filtered.length"><td colspan="7" class="py-8 text-center text-slate-500 dark:text-slate-400">ไม่พบข้อมูลพนักงาน</td></tr>
  </tbody></table></div><p class="border-t border-slate-100 dark:border-slate-700 px-4 py-3 text-xs text-slate-500 dark:text-slate-400">แสดง {{ filtered.length }} จาก {{ employees.length }} รายการ<template v-if="!signaturesLoading && !signatureLoadError"> · มีลายเซ็น {{ signedCount }} รายการ</template></p></section>

  <section v-if="shownCompanies.length" class="card mt-6 p-5">
    <h2 class="font-semibold">บริษัทและโลโก้หัวเอกสาร</h2>
    <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">ใช้ในหน้าเลือกบริษัทและหัวเอกสาร/PDF/Excel เก็บไว้ใน IT Hub อัปเดตเมื่อกด “ดึงข้อมูล E-Procurement”<template v-if="shownCompanies[0]?.synced_at"> · ล่าสุด {{ fmtDateTime(shownCompanies[0].synced_at) }}</template></p>
    <div class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3"><div v-for="c in shownCompanies" :key="c.id" class="flex items-center gap-3 rounded-xl border border-slate-200 p-3 dark:border-slate-700"><div class="flex h-14 w-24 shrink-0 items-center justify-center rounded bg-white p-1"><img v-if="logoUrl(c)" :src="logoUrl(c)!" :alt="`โลโก้ ${c.name}`" class="max-h-full max-w-full object-contain" /></div><div class="min-w-0"><p class="text-sm font-medium">{{ c.name }}</p><p class="text-xs text-slate-500 dark:text-slate-400">{{ c.code }}</p></div></div></div>
  </section>

  <Modal v-if="signing" :title="`ลายเซ็น ${signing.full_name}`" wide @close="closeSignature">
    <form class="space-y-4" @submit.prevent="signatureAction('set')">
      <p class="text-sm text-slate-600 dark:text-slate-300">ใช้เป็นตัวเลือก “ลายเซ็นที่บันทึกไว้” เมื่อพนักงานคนนี้เปิดลิงก์ลงนามจากอีเมล — เจ้าตัวยังต้องตรวจและกดยืนยันเองทุกครั้ง หรือวาดใหม่ได้<template v-if="(signing.member_ids?.length || 1) > 1"> · มีผลกับทุกบริษัทของรายการนี้</template></p>
      <div class="rounded-xl border border-slate-200 p-3 dark:border-slate-700">
        <p class="label">ลายเซ็นที่เก็บใน IT Hub</p>
        <SignatureImage v-if="signatureOf(signing)" :src="signatureOf(signing)!" alt="ลายเซ็นที่เก็บไว้" class="mx-auto h-24 max-w-full rounded bg-white object-contain" />
        <p v-else class="text-sm text-slate-500 dark:text-slate-400">ยังไม่มีลายเซ็น</p>
        <p class="mt-2 text-xs text-slate-500 dark:text-slate-400">{{ sourceOf(signing) === 'manual' ? 'ตั้งใน IT Hub — การดึงข้อมูล E-Procurement จะไม่เขียนทับ' : signing.source_user_id ? 'คัดลอกจาก E-Procurement — อัปเดตเมื่อกด “ดึงข้อมูล E-Procurement”' : 'พนักงานที่เพิ่มเอง' }}</p>
      </div>
      <div class="flex flex-wrap gap-3 text-sm"><label class="choice"><input v-model="signatureMode" type="radio" value="draw" :disabled="signatureBusy" /> วาดลายเซ็น</label><label class="choice"><input v-model="signatureMode" type="radio" value="upload" :disabled="signatureBusy" /> อัปโหลดรูป</label></div>
      <SignaturePad v-if="signatureMode === 'draw'" v-model="signatureData" />
      <div v-else class="space-y-3"><label for="employee_signature_file" class="label">ไฟล์ PNG, JPG หรือ WebP (ไม่เกิน 8 MB)</label><input id="employee_signature_file" type="file" accept="image/png,image/jpeg,image/webp" class="input" :disabled="signatureBusy" @change="uploadSignature" /><p v-if="signatureReading" class="text-sm text-slate-500 dark:text-slate-400">กำลังอ่านรูป...</p><SignatureImage v-if="signatureData" :src="signatureData" alt="ตัวอย่างลายเซ็นใหม่" class="mx-auto h-28 max-w-full rounded bg-white object-contain" /></div>
      <p v-if="signatureError" role="alert" class="field-error">{{ signatureError }}</p>
      <div class="flex flex-wrap gap-2">
        <button class="btn-primary" :disabled="signatureBusy || signatureReading || !signatureData">{{ signatureBusy ? 'กำลังบันทึก...' : 'บันทึกลายเซ็น' }}</button>
        <button v-if="signatureOf(signing)" type="button" class="btn-danger" :disabled="signatureBusy" @click="signatureAction('remove')">ลบลายเซ็น</button>
        <button v-if="signing.source_user_id && sourceOf(signing) === 'manual'" type="button" class="btn-secondary" :disabled="signatureBusy" @click="signatureAction('reset')">ใช้ตาม E-Procurement</button>
      </div>
    </form>
  </Modal>

  <Modal v-if="deleting" title="ยืนยันการลบพนักงาน" @close="!busy && (deleting = null)">
    <div class="space-y-3 text-sm">
      <p class="break-words font-semibold">{{ deleting.full_name }} {{ deleting.email ? '(' + deleting.email + ')' : '' }}</p>
      <p>ลบออกจากรายชื่อใน IT Hub สำหรับทุกบริษัทด้านล่างนี้หรือไม่?</p>
      <ul class="list-disc pl-5"><li v-for="name in companyNames(deleting)" :key="name">{{ name }}</li></ul>
      <p>เอกสารและลายเซ็นที่ลงนามแล้วจะยังอยู่</p>
      <p v-if="deleting.source_user_id">ข้อมูลใน E-Procurement จะไม่เปลี่ยน และการดึงข้อมูลครั้งถัดไปจะไม่เพิ่มรายการนี้กลับมา</p>
      <p v-if="deleteError" role="alert" class="field-error">{{ deleteError }}</p>
      <div class="flex justify-end gap-2">
        <button class="btn-secondary" :disabled="busy" @click="deleting = null">ยกเลิก</button>
        <button class="btn-danger" :disabled="busy" @click="deleteEmployee">{{ busy ? 'กำลังลบ...' : 'ยืนยันการลบ' }}</button>
      </div>
    </div>
  </Modal>

  <Modal v-if="editing" :title="editing === 'new' ? 'เพิ่มพนักงาน' : 'แก้ไขพนักงาน'" @close="!busy && (editing = null)">
    <form class="space-y-4" @submit.prevent="save">
      <div v-if="grouped" class="rounded-lg bg-slate-50 dark:bg-slate-900 p-3 text-sm text-slate-600 dark:text-slate-300"><p>แก้ไขข้อมูลร่วมกันสำหรับทุกบริษัทที่แสดงในรายการนี้</p><p v-for="name in companyNames(editing as Employee)" :key="name">{{ name }}</p></div>
      <div v-for="field in (['full_name','company','department','position','email','phone'] as const)" v-show="field !== 'company' || !grouped" :key="field"><label :for="field" class="label">{{ {full_name:'ชื่อ-นามสกุล *',company:'บริษัท *',department:'ฝ่าย / แผนก',position:'ตำแหน่ง',email:'E-mail',phone:'เบอร์ติดต่อ'}[field] }}</label><input :id="field" v-model="form[field]" :type="field === 'email' ? 'email' : 'text'" :required="field === 'full_name' || field === 'company' || (field === 'email' && form.can_approve)" :class="['input', errors[field] && 'input-error']" :maxlength="field === 'phone' ? 50 : field === 'full_name' || field === 'email' ? 150 : 255" /><p v-if="errors[field]" class="field-error">{{ errors[field] }}</p></div>
      <div class="rounded-xl border border-slate-200 p-3 dark:border-slate-700">
        <p class="label">ลายเซ็น</p>
        <template v-if="editing !== 'new'">
          <SignatureImage v-if="signatureOf(editing as Employee)" :src="signatureOf(editing as Employee)!" :alt="`ลายเซ็น ${(editing as Employee).full_name}`" class="mx-auto h-20 max-w-full rounded bg-white object-contain" />
          <p v-else class="text-sm text-slate-500 dark:text-slate-400">{{ signaturesLoading ? 'กำลังโหลด...' : 'ยังไม่มีลายเซ็น' }}</p>
          <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ sourceOf(editing as Employee) === 'manual' ? 'ตั้งใน IT Hub' : (editing as Employee).source_user_id ? 'คัดลอกจาก E-Procurement (อัปเดตเมื่อกด “ดึงข้อมูล E-Procurement”)' : '' }} <button v-if="signatureOf(editing as Employee) || sourceOf(editing as Employee) === 'manual'" type="button" class="underline" :disabled="busy" @click="manageSignature(editing as Employee)">ลบ / ใช้ตาม E-Procurement</button></p>
        </template>
        <div class="mt-3 flex flex-wrap gap-3 text-sm"><label class="choice"><input v-model="formSigMode" type="radio" value="keep" :disabled="busy" /> {{ editing === 'new' ? 'ไม่ใส่ตอนนี้' : 'คงเดิม' }}</label><label class="choice"><input v-model="formSigMode" type="radio" value="draw" :disabled="busy" /> วาดลายเซ็น</label><label class="choice"><input v-model="formSigMode" type="radio" value="upload" :disabled="busy" /> อัปโหลดรูป</label></div>
        <SignaturePad v-if="formSigMode === 'draw'" v-model="formSigData" class="mt-3" />
        <div v-else-if="formSigMode === 'upload'" class="mt-3 space-y-2"><input type="file" accept="image/png,image/jpeg,image/webp" class="input" aria-label="ไฟล์ลายเซ็น" :disabled="busy" @change="uploadFormSignature" /><p v-if="formSigReading" class="text-sm text-slate-500 dark:text-slate-400">กำลังอ่านรูป...</p><SignatureImage v-if="formSigData" :src="formSigData" alt="ตัวอย่างลายเซ็นใหม่" class="mx-auto h-24 max-w-full rounded bg-white object-contain" /></div>
        <p v-if="errors.signature_data" class="field-error">{{ errors.signature_data }}</p>
      </div>
      <label class="flex gap-2 text-sm"><input v-model="form.is_active" type="checkbox" /> ใช้งาน</label><label class="flex gap-2 text-sm"><input v-model="form.can_approve" type="checkbox" /> หัวหน้าฝ่าย / ผู้อนุมัติ (ต้องมี E-mail)</label>
      <button class="btn-primary w-full" :disabled="busy || formSigReading || (formSigMode !== 'keep' && !formSigData)">{{ busy ? 'กำลังบันทึก...' : 'บันทึก' }}</button>
    </form>
  </Modal>
</template>
