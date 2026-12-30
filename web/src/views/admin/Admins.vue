<script setup lang="ts">
import SignatureImage from '@/components/SignatureImage.vue'
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { api, ApiError, type AdminRow } from '@/api'
import Icon from '@/components/Icon.vue'
import Modal from '@/components/Modal.vue'
import SignaturePad from '@/components/SignaturePad.vue'
import { fmtDateTime } from '@/format'
import { auth, toast } from '@/store'

const admins = ref<AdminRow[]>([])
const query = ref('')
const status = ref('all')
const loading = ref(true)
const loadError = ref('')
const activeCount = computed(() => admins.value.filter((row) => row.is_active).length)
const visibleAdmins = computed(() => {
  const search = query.value.trim().toLowerCase()
  return admins.value.filter((row) =>
    (status.value === 'all' || Boolean(row.is_active) === (status.value === 'active')) &&
    (row.username.toLowerCase().includes(search) || row.display_name.toLowerCase().includes(search)),
  )
})
const editing = ref<AdminRow | 'new' | null>(null)
const saving = ref(false)
const editingSelf = computed(() => Boolean(editing.value && editing.value !== 'new' && editing.value.id === auth.admin?.id))
const f = reactive({ username: '', display_name: '', password: '', is_active: true })
const errors = ref<Record<string, string>>({})
const passwordOpen = ref(false)
const passwordBusy = ref(false)
const pw = reactive({ current_password: '', new_password: '' })
const pwErrors = ref<Record<string, string>>({})
const signatureEditing = ref<AdminRow | null>(null)
const signatureMode = ref<'draw' | 'upload'>('draw')
const signatureData = ref('')
const signatureError = ref('')
const signatureBusy = ref(false)
const signatureLoading = ref(false)
let signatureReadVersion = 0
watch(signatureMode, () => { signatureReadVersion++; signatureData.value = ''; signatureError.value = ''; signatureLoading.value = false })
function openSignature(row: AdminRow) {
  signatureReadVersion++
  signatureEditing.value = row
  signatureMode.value = 'draw'
  signatureData.value = ''
  signatureError.value = ''
  signatureLoading.value = false
}
function closeSignature() {
  if (signatureBusy.value) return
  signatureReadVersion++
  signatureEditing.value = null
  signatureData.value = ''
}
async function uploadSignature(event: Event) {
  const file = (event.target as HTMLInputElement).files?.[0]
  if (!file) return
  signatureData.value = ''
  signatureError.value = ''
  if (!['image/png','image/jpeg','image/webp'].includes(file.type) || file.size > 8*1024*1024) {
    signatureError.value = 'เลือกไฟล์ PNG, JPG หรือ WebP ขนาดไม่เกิน 8 MB'
    return
  }
  const version = ++signatureReadVersion
  signatureLoading.value = true
  try {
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
    if (version !== signatureReadVersion) return
    if (png.length > 180000) throw new Error('รูปมีขนาดใหญ่เกินไป กรุณาครอปเฉพาะลายเซ็นแล้วเลือกใหม่')
    signatureData.value = png
  } catch(e) { if (version === signatureReadVersion) signatureError.value = e instanceof Error ? e.message : 'อ่านรูปไม่สำเร็จ กรุณาเลือกไฟล์ใหม่' }
  finally { if (version === signatureReadVersion) signatureLoading.value = false }
}
async function saveSignature(remove = false) {
  if (!signatureEditing.value || signatureBusy.value) return
  signatureBusy.value = true
  signatureError.value = ''
  try {
    const path = `/admin/admins/${signatureEditing.value.id}/signature`
    admins.value = remove ? await api.del<AdminRow[]>(path) : await api.put<AdminRow[]>(path,{signature_data:signatureData.value})
    signatureEditing.value = null
    signatureData.value = ''
    toast(remove ? 'ลบลายเซ็นประจำบัญชีแล้ว ลายเซ็นในใบงานเดิมยังคงอยู่' : 'บันทึกลายเซ็นสำหรับเอกสารเจ้าหน้าที่ IT แล้ว')
  } catch(e) { signatureError.value = (e as Error).message }
  finally { signatureBusy.value = false }
}

async function load() {
  loading.value = true
  loadError.value = ''
  try {
    admins.value = await api.get<AdminRow[]>('/admin/admins')
  } catch (e) {
    loadError.value = (e as Error).message
  } finally {
    loading.value = false
  }
}
onMounted(load)

function open(row: AdminRow | 'new') {
  editing.value = row
  errors.value = {}
  Object.assign(f, row === 'new' ? { username: '', display_name: '', password: '', is_active: true } : { username: row.username, display_name: row.display_name, password: '', is_active: !!row.is_active })
}

async function save() {
  const row = editing.value
  if (!row || saving.value) return
  saving.value = true
  errors.value = {}
  try {
    admins.value =
      row === 'new'
        ? await api.post<AdminRow[]>('/admin/admins', f)
        : await api.put<AdminRow[]>(`/admin/admins/${row.id}`, { display_name: f.display_name, is_active: f.is_active, password: f.password })
    const me = admins.value.find((admin) => admin.id === auth.admin?.id)
    if (me && auth.admin) auth.admin.display_name = me.display_name
    closeEdit(true)
    toast(row === 'new' ? 'เพิ่มบัญชีผู้ดูแลแล้ว' : 'บันทึกบัญชีผู้ดูแลแล้ว')
  } catch (e) {
    if (e instanceof ApiError) errors.value = e.errors
    toast((e as Error).message, 'error')
  } finally {
    saving.value = false
  }
}

function closeEdit(saved = false) {
  if (saving.value && !saved) return
  editing.value = null
  f.password = ''
}

function closePassword() {
  if (passwordBusy.value) return
  passwordOpen.value = false
  Object.assign(pw, { current_password: '', new_password: '' })
  pwErrors.value = {}
}

async function changePassword() {
  if (passwordBusy.value) return
  passwordBusy.value = true
  pwErrors.value = {}
  try {
    await api.post('/auth/password', pw)
    passwordOpen.value = false
    Object.assign(pw, { current_password: '', new_password: '' })
    toast('เปลี่ยนรหัสผ่านแล้ว')
  } catch (e) {
    if (e instanceof ApiError) pwErrors.value = e.errors
    toast((e as Error).message, 'error')
  } finally {
    passwordBusy.value = false
  }
}
</script>

<template>
  <header class="flex flex-wrap items-start justify-between gap-4">
    <div>
      <h1 class="text-2xl font-bold">จัดการบัญชีผู้ดูแล</h1>
      <p class="mt-1 text-sm text-slate-600 dark:text-slate-300">บัญชีสำหรับเข้าสู่ระบบ Admin ของ IT Hub</p>
    </div>
    <div class="flex flex-wrap gap-2">
      <button class="btn-secondary" @click="passwordOpen = true"><Icon name="key" :size="16" /> เปลี่ยนรหัสผ่านของฉัน</button>
      <button class="btn-primary" :disabled="loading || !!loadError" @click="open('new')"><Icon name="plus" :size="16" /> เพิ่มผู้ดูแล</button>
    </div>
  </header>

  <section class="card mt-6 overflow-hidden" aria-label="รายการบัญชีผู้ดูแล" :aria-busy="loading">
    <div class="flex flex-wrap items-end justify-between gap-x-6 gap-y-3 border-b border-slate-200 p-4 dark:border-slate-700 sm:p-5">
      <div class="flex w-full flex-wrap gap-3 sm:w-auto">
        <div class="min-w-0 flex-1 sm:w-64 sm:flex-none">
          <label class="label" for="admin_search">ค้นหาบัญชี</label>
          <input id="admin_search" v-model="query" type="search" class="input" placeholder="ชื่อที่แสดงหรือชื่อผู้ใช้" />
        </div>
        <div>
          <label class="label" for="admin_status">สถานะ</label>
          <select id="admin_status" v-model="status" class="input">
            <option value="all">ทั้งหมด</option>
            <option value="active">เปิดใช้งาน</option>
            <option value="inactive">ปิดใช้งาน</option>
          </select>
        </div>
      </div>
      <p v-if="!loading && !loadError" class="text-sm text-slate-600 dark:text-slate-300" aria-live="polite">
        แสดง {{ visibleAdmins.length }} จาก {{ admins.length }} บัญชี · เปิดใช้งาน {{ activeCount }} บัญชี
      </p>
    </div>

    <p v-if="loading" role="status" class="p-6 text-sm text-slate-600 dark:text-slate-300">กำลังโหลดบัญชีผู้ดูแล…</p>
    <div v-else-if="loadError" class="flex flex-wrap items-center gap-3 p-6">
      <p role="alert" class="field-error">{{ loadError }}</p>
      <button class="btn-secondary" @click="load">ลองใหม่</button>
    </div>
    <div v-else-if="!visibleAdmins.length" class="space-y-3 p-6 text-center">
      <p class="text-sm text-slate-600 dark:text-slate-300">{{ admins.length ? 'ไม่พบบัญชีที่ตรงกับการค้นหา' : 'ยังไม่มีบัญชีผู้ดูแล' }}</p>
      <button v-if="admins.length" class="btn-secondary" @click="query = ''; status = 'all'">ล้างตัวกรอง</button>
    </div>
    <div v-else class="table-wrap">
      <table class="table min-w-0 max-md:block">
        <thead class="max-md:sr-only">
          <tr><th scope="col">บัญชี</th><th scope="col">สถานะ</th><th scope="col">เข้าระบบล่าสุด</th><th scope="col">ลายเซ็น</th><th scope="col">จัดการ</th></tr>
        </thead>
        <tbody class="max-md:block max-md:divide-y max-md:divide-slate-200 dark:max-md:divide-slate-700">
          <tr v-for="a in visibleAdmins" :key="a.id" class="max-md:grid max-md:grid-cols-2 max-md:gap-x-3 max-md:gap-y-2 max-md:px-4 max-md:py-3 [&>td]:max-md:border-0 [&>td]:max-md:p-0">
            <td class="min-w-0 max-md:col-span-2 max-md:block">
              <p class="break-words font-semibold">{{ a.display_name }} <span v-if="a.id === auth.admin?.id" class="text-xs font-normal text-slate-500 dark:text-slate-400">(คุณ)</span></p>
              <p class="break-all font-mono text-xs text-slate-600 dark:text-slate-300">{{ a.username }}</p>
            </td>
            <td class="max-md:block">
              <span :class="['inline-block whitespace-nowrap rounded-full px-2 py-0.5 text-xs font-semibold', a.is_active ? 'bg-emerald-50 dark:bg-emerald-900/40 text-emerald-700 dark:text-emerald-300' : 'bg-slate-100 dark:bg-slate-900 text-slate-600 dark:text-slate-300']">
                {{ a.is_active ? 'เปิดใช้งาน' : 'ปิดใช้งาน' }}
              </span>
            </td>
            <td class="text-sm text-slate-600 dark:text-slate-300 max-md:block">
              <span class="block text-xs md:hidden">เข้าระบบล่าสุด</span>
              {{ a.last_login_at ? fmtDateTime(a.last_login_at) : 'ยังไม่เคยเข้าสู่ระบบ' }}
            </td>
            <td class="max-md:block">
              <button class="btn-ghost px-2 py-1" :aria-label="`จัดการลายเซ็น ${a.display_name}`" @click="openSignature(a)">
                <SignatureImage v-if="a.signature_data" :src="a.signature_data" :alt="`ลายเซ็น ${a.display_name}`" class="h-10 w-24 rounded bg-white object-contain" />
                <span v-else class="text-xs text-brand-700 dark:text-brand-300">เพิ่มลายเซ็น</span>
              </button>
            </td>
            <td class="max-md:block max-md:text-right">
              <button class="btn-secondary whitespace-nowrap px-2 py-1" :aria-label="`แก้ไข ${a.display_name}`" @click="open(a)"><Icon name="edit" :size="16" /> แก้ไข</button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>

  <Modal v-if="passwordOpen" title="เปลี่ยนรหัสผ่านของฉัน" @close="closePassword">
    <form class="space-y-4" @submit.prevent="changePassword">
      <div>
        <label class="label" for="current_password">รหัสผ่านปัจจุบัน</label>
        <input id="current_password" v-model="pw.current_password" type="password" autocomplete="current-password" required :disabled="passwordBusy" :class="['input', pwErrors.current_password && 'input-error']" />
        <p v-if="pwErrors.current_password" class="field-error">{{ pwErrors.current_password }}</p>
      </div>
      <div>
        <label class="label" for="new_password">รหัสผ่านใหม่ (อย่างน้อย 8 ตัวอักษร)</label>
        <input id="new_password" v-model="pw.new_password" type="password" autocomplete="new-password" required minlength="8" :disabled="passwordBusy" :class="['input', pwErrors.new_password && 'input-error']" />
        <p v-if="pwErrors.new_password" class="field-error">{{ pwErrors.new_password }}</p>
      </div>
      <button class="btn-primary w-full" :disabled="passwordBusy">{{ passwordBusy ? 'กำลังบันทึก…' : 'เปลี่ยนรหัสผ่าน' }}</button>
    </form>
  </Modal>

  <Modal v-if="signatureEditing" :title="`ลายเซ็น ${signatureEditing.display_name}`" wide @close="closeSignature">
    <form class="space-y-4" @submit.prevent="saveSignature()">
      <p class="text-sm text-slate-600 dark:text-slate-300">ใช้ในช่อง “เจ้าหน้าที่เทคโนโลยีสารสนเทศ” เมื่อเจ้าของบัญชีส่งผลดำเนินการหรือปิดงาน ชื่อที่แสดงของบัญชีจะใช้เป็นชื่อผู้ลงนามในเอกสาร</p>
      <div v-if="signatureEditing.signature_data" class="rounded-xl border border-slate-200 dark:border-slate-700 p-3"><p class="label">ลายเซ็นที่บันทึกไว้</p><SignatureImage :src="signatureEditing.signature_data" alt="ลายเซ็นที่บันทึกไว้" class="bg-white rounded mx-auto h-24 max-w-full object-contain" /><p class="mt-2 text-xs text-slate-500 dark:text-slate-400">อัปเดต {{ fmtDateTime(signatureEditing.signature_updated_at) }}</p></div>
      <div class="flex flex-wrap gap-3 text-sm"><label class="choice"><input v-model="signatureMode" type="radio" value="draw" :disabled="signatureBusy" /> วาดลายเซ็น</label><label class="choice"><input v-model="signatureMode" type="radio" value="upload" :disabled="signatureBusy" /> อัปโหลดรูป</label></div>
      <SignaturePad v-if="signatureMode === 'draw'" v-model="signatureData" />
      <div v-else class="space-y-3"><label for="admin_signature_file" class="label">ไฟล์ PNG, JPG หรือ WebP (ไม่เกิน 8 MB)</label><input id="admin_signature_file" type="file" accept="image/png,image/jpeg,image/webp" class="input" :disabled="signatureBusy" @change="uploadSignature" /><p v-if="signatureLoading" class="text-sm text-slate-500 dark:text-slate-400">กำลังอ่านรูป...</p><SignatureImage v-if="signatureData" :src="signatureData" alt="ตัวอย่างลายเซ็นใหม่" class="bg-white rounded mx-auto h-28 max-w-full object-contain" /></div>
      <p v-if="signatureError" role="alert" class="field-error">{{ signatureError }}</p>
      <div class="flex flex-wrap gap-2"><button class="btn-primary" :disabled="signatureBusy || signatureLoading || !signatureData">{{ signatureBusy ? 'กำลังบันทึก...' : 'บันทึกลายเซ็น' }}</button><button v-if="signatureEditing.signature_data" type="button" class="btn-danger" :disabled="signatureBusy" @click="saveSignature(true)">ลบลายเซ็นประจำบัญชี</button></div>
    </form>
  </Modal>

  <Modal v-if="editing" :title="editing === 'new' ? 'เพิ่มผู้ดูแล' : 'แก้ไขผู้ดูแล'" @close="closeEdit()">
    <form @submit.prevent="save">
      <fieldset class="space-y-4" :disabled="saving">
        <div>
          <label class="label" for="a_username">ชื่อผู้ใช้</label>
          <input id="a_username" v-model="f.username" required minlength="3" maxlength="50" :disabled="editing !== 'new'" :class="['input font-mono', errors.username && 'input-error']" autocomplete="off" />
          <p v-if="errors.username" class="field-error">{{ errors.username }}</p>
        </div>
        <div>
          <label class="label" for="a_display">ชื่อที่แสดง</label>
          <input id="a_display" v-model="f.display_name" required maxlength="100" :class="['input', errors.display_name && 'input-error']" />
          <p v-if="errors.display_name" class="field-error">{{ errors.display_name }}</p>
        </div>
        <div>
          <label class="label" for="a_password">{{ editing === 'new' ? 'รหัสผ่าน (อย่างน้อย 8 ตัวอักษร)' : 'รหัสผ่านใหม่ (เว้นว่างเพื่อใช้รหัสเดิม)' }}</label>
          <input id="a_password" v-model="f.password" :required="editing === 'new'" minlength="8" type="password" autocomplete="new-password" :class="['input', errors.password && 'input-error']" />
          <p v-if="errors.password" class="field-error">{{ errors.password }}</p>
        </div>
        <label v-if="editing !== 'new'" class="flex items-center gap-2 text-sm">
          <input v-model="f.is_active" :disabled="editingSelf" type="checkbox" class="size-4 accent-brand-700" /> เปิดใช้งาน
        </label>
        <p v-if="errors.is_active" class="field-error">{{ errors.is_active }}</p>
        <p v-if="editingSelf" class="text-xs text-slate-600 dark:text-slate-300">บัญชีที่คุณกำลังใช้งานต้องเปิดใช้งานอยู่</p>
        <p v-else-if="editing !== 'new' && !f.is_active" class="text-xs text-slate-600 dark:text-slate-300">เมื่อบันทึก บัญชีนี้จะเข้าใช้ระบบ Admin ไม่ได้</p>
      </fieldset>
      <button class="btn-primary mt-4 w-full" :disabled="saving">{{ saving ? 'กำลังบันทึก…' : 'บันทึกบัญชี' }}</button>
    </form>
  </Modal>
</template>
