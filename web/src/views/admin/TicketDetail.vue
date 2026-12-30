<script setup lang="ts">
import { computed, nextTick, reactive, ref, watch } from 'vue'
import { api, ApiError, photoUrl, type SignatureNotice, type AdminRow, type Ticket, type TicketStatus, type Approver, type PurchaseFields, type BorrowItem, type ArchiveStatus, type Approval } from '@/api'
import Icon from '@/components/Icon.vue'
import StatusBadge from '@/components/StatusBadge.vue'
import ServiceRequestPrint from '@/components/ServiceRequestPrint.vue'
import DocumentPrint from '@/components/DocumentPrint.vue'
import PurchaseSignatures from '@/components/PurchaseSignatures.vue'
import RequestEditControls from '@/components/RequestEditControls.vue'
import TicketCompanyEdit from '@/components/TicketCompanyEdit.vue'
import { purchasePrintDocument } from '@/purchasePrint'
import { emailAddress, emailPrintDocument } from '@/emailPrint'
import SignatureImage from '@/components/SignatureImage.vue'
import { signaturesReady } from '@/signatureTrim'
import { purchaseItemLabels } from '@/requestEdits'
import { fmtDate, fmtDateTime } from '@/format'
import { markSignaturesRead, markTicketRead, signedNotices } from '@/notifications'
import { auth, meta, toast } from '@/store'
import { typeInfo } from '@/ticketTypes'
import { DEFAULT_COMPANY_NAME, ticketCompany } from '@/companies'

const props = defineProps<{ id: number }>()

const ticket = ref<Ticket | null>(null)
const admins = ref<AdminRow[]>([])
const error = ref('')
const errors = ref<Record<string, string>>({})
const saving = ref(false)
const photoOpen = ref(false)
const sendingApproval = ref(false)
const approvers = ref<Approver[]>([])
const selectedManager = ref<number | ''>('')
const sendingManager = ref(false)
/** FM-IT-009 ผู้จัดการฝ่าย: optional, any time before rejection/cancel (also after done); never gates the status. */
async function requestManager() {
  if (sendingManager.value || !selectedManager.value) return
  sendingManager.value = true
  try {
    const t = await api.post<Ticket>(`/admin/tickets/${props.id}/manager-approval`, { approver_id: selectedManager.value })
    ticket.value = t
    const a = t.email_manager_approval
    if (a?.mail_status === 'failed') toast(a.mail_error || 'บันทึกแล้ว แต่ส่งอีเมลไม่สำเร็จ', 'error')
    else toast('ส่งอีเมลขอลายเซ็นผู้จัดการฝ่ายแล้ว')
  } catch (e) { if (e instanceof ApiError) errors.value = e.errors; toast((e as Error).message, 'error') }
  finally { sendingManager.value = false }
}
const selectedApprover = ref<number | ''>('')
const selectedCompletionApprover = ref<number | ''>('')
const selectedMdApprover = ref<number | ''>('')
const sendingCompletion = ref(false)
const refreshing = ref(false)
const signingIt = ref(false)
const purchaseBusy = ref(false)
const archiveBusy=ref(false)
const archiveLabels:Record<string,string>={pending:'รอส่งเอกสารไป NAS',processing:'กำลังสร้าง PDF / ส่งไป NAS',sent:'ส่งเอกสารไป NAS สำเร็จ',failed:'ส่งเอกสารไป NAS ไม่สำเร็จ',obsolete:'มีเอกสารฉบับใหม่กว่าหรือเปิดงานใหม่แล้ว'}
async function refreshArchive(retry=false){
  if(archiveBusy.value||!ticket.value)return
  archiveBusy.value=true
  const id=props.id
  try{const result=retry?await api.post<ArchiveStatus>(`/admin/tickets/${id}/archive/retry`):((await api.get<Ticket>(`/admin/tickets/${id}`)).nas_archive||null);if(ticket.value?.id===id){ticket.value.nas_archive=result;if(retry)toast('เข้าคิวส่งเอกสารไป NAS ที่ตั้งค่าปัจจุบันแล้ว')}}
  catch(e){toast((e as Error).message,'error')}finally{archiveBusy.value=false}
}
const borrowDeciding = ref(false),borrowNote = ref('')
async function decideBorrow(decision:'approved'|'rejected') {
  if(borrowDeciding.value||saving.value||purchaseBusy.value)return
  borrowDeciding.value=true
  const decidingId=props.id
  try {
    const updated=await api.post<Ticket>(`/admin/tickets/${decidingId}/borrow-approval`,{decision,decision_note:borrowNote.value})
    if(props.id===decidingId){fill(updated);borrowNote.value='';toast(decision==='approved'?'อนุมัติและเพิ่มเข้าบันทึก FM-IT-008 แล้ว':'บันทึกผลไม่อนุมัติแล้ว')}
  }catch(e){toast((e as Error).message,'error')}
  finally{borrowDeciding.value=false}
}
const ownSignatureAvailable = computed(() => !!admins.value.find(a => a.id === auth.admin?.id)?.signature_data)
async function signIt() {
  if (signingIt.value) return
  signingIt.value = true
  try {
    ticket.value = await api.post<Ticket>(`/admin/tickets/${props.id}/it-signature`)
    toast('บันทึกลายเซ็นเจ้าหน้าที่ IT สำหรับเอกสารแล้ว')
  } catch(e) { toast((e as Error).message,'error') }
  finally { signingIt.value = false }
}
type CompletionStage = 'completion' | 'completion_md'
/** Result sign-offs: FM-IT-003 has ผอ./ผจก. only; FM-IT-010 adds ผู้ช่วยกรรมการผู้จัดการ, both needed before closing. */
const completionRoles = computed(() => {
  const t = ticket.value
  if (!t) return []
  const unchanged = (t.resolution || '') === f.resolution.trim() && !emailResultDirty.value
  const role = (key: CompletionStage, label: string, a: Approval | null | undefined, current: boolean | undefined, select: typeof selectedCompletionApprover) => ({
    key, label, a: a ?? null, select, current: !!current && unchanged,
    signed: !!a && !!current && unchanged && a.status === 'approved',
    pending: !!a && !!current && unchanged && a.status === 'pending',
  })
  const list = [role('completion', 'ผอ./ผจก. ฝ่ายสนับสนุนและติดตั้ง', t.completion_approval, t.completion_approval_current, selectedCompletionApprover)]
  if (t.completion_required && t.type === 'service') list.push(role('completion_md', 'ผู้ช่วยกรรมการผู้จัดการ', t.completion_md_approval, t.completion_md_approval_current, selectedMdApprover))
  return list
})
const completionApproved = computed(() => completionRoles.value.length > 0 && completionRoles.value.every(r => r.signed))
/** Roles that still need a first request for the current result (the main button sends all of them together). */
const completionToRequest = computed(() => completionRoles.value.filter(r => !r.signed && !r.pending))
function syncCompletionSelects(t: Ticket) {
  selectedCompletionApprover.value = t.completion_approval?.employee_id ?? t.default_completion_approver_id ?? ''
  selectedMdApprover.value = t.completion_md_approval?.employee_id ?? t.default_completion_md_approver_id ?? ''
}
async function requestCompletion(roles?: CompletionStage[]) {
  if (sendingCompletion.value || saving.value || readingResultImages.value) return
  sendingCompletion.value = true
  errors.value = {}
  try {
    const service = !!ticket.value?.completion_required && ticket.value.type === 'service'
    const t = await api.post<Ticket>(`/admin/tickets/${props.id}/completion-approval`, {
      approver_id: selectedCompletionApprover.value, resolution: f.resolution,
      ...(ticket.value?.type==='email'?{email_result:f.email_result}:{}),
      ...(service ? { md_approver_id: selectedMdApprover.value } : {}), ...(roles ? { roles } : {}),
    })
    ticket.value = t
    syncCompletionSelects(t)
    f.resolution = t.resolution || ''
    if(t.email_result) f.email_result=structuredClone(t.email_result)
    const rows = [t.completion_approval, ...(service ? [t.completion_md_approval] : [])]
    const failed = rows.find(a => a?.mail_status === 'failed')
    if (failed) toast(failed.mail_error || 'บันทึกผลแล้ว แต่ส่งอีเมลไม่สำเร็จ', 'error')
    else toast(t.type === 'repair' ? 'ส่งอีเมลขอลายเซ็น ผอ./ผจก. รับรองผลงานซ่อมแล้ว' : 'ส่งอีเมลขอลายเซ็นรับรองผลก่อนปิดงานแล้ว')
  } catch(e) { if (e instanceof ApiError) errors.value = e.errors; toast((e as Error).message,'error') }
  finally { sendingCompletion.value = false }
}
async function refreshApproval() {
  refreshing.value = true
  try {
    const previous = ticket.value
    const updated = await api.get<Ticket>(`/admin/tickets/${props.id}`)
    if (f.status === previous?.status) f.status = updated.status
    if (f.resolution === (previous?.resolution || '')) f.resolution = updated.resolution || ''
    ticket.value = updated
  }
  catch(e) { toast((e as Error).message,'error') }
  finally { refreshing.value = false }
}
async function resendApproval() {
  sendingApproval.value = true
  try {
    fill(await api.post<Ticket>(`/admin/tickets/${props.id}/approval/resend`, { approver_id: selectedApprover.value }))
    if (ticket.value?.approval?.mail_status === 'sent') toast('ส่งอีเมลขอลงนามใหม่แล้ว ลิงก์เดิมถูกยกเลิก')
    else toast(ticket.value?.approval?.mail_error || 'ส่งอีเมลไม่สำเร็จ', 'error')
  } catch(e) { toast((e as Error).message, 'error') }
  finally { sendingApproval.value = false }
}

const f = reactive({
  status: 'new' as TicketStatus,
  priority: 'normal',
  assigned_to: '' as string | number,
  resolution: '',
  email_result: {created:false, assigned_email:'', images:[] as string[]},
  fix_method: '',
  outsource_vendor: '',
  note: '',
  note_public: true,
  purchase_fields: {vendor:'',vendor_phone:'',quotation:'',quotation_date:'',amount:'',vat:''} as PurchaseFields,
})

const emailResultDirty = computed(()=>ticket.value?.type==='email' && JSON.stringify(f.email_result)!==JSON.stringify(ticket.value.email_result||{created:ticket.value.status==='done',assigned_email:'',images:[]}))
const readingResultImages=ref(false)
async function addResultImages(event:Event) {
  const input=event.target as HTMLInputElement
  const files=Array.from(input.files||[])
  if(f.email_result.images.length+files.length>4){toast('แนบรูปได้ไม่เกิน 4 รูป','error');input.value='';return}
  readingResultImages.value=true
  try {
    const images:string[]=[]
    for(const file of files){
      if(!['image/jpeg','image/png','image/webp'].includes(file.type)||file.size>8*1024*1024) throw new Error('รองรับ JPG, PNG, WebP ขนาดไม่เกิน 8 MB')
      const bitmap=await createImageBitmap(file)
      const scale=Math.min(1,1280/Math.max(bitmap.width,bitmap.height))
      const canvas=document.createElement('canvas');canvas.width=Math.max(1,Math.round(bitmap.width*scale));canvas.height=Math.max(1,Math.round(bitmap.height*scale))
      const ctx=canvas.getContext('2d')!;ctx.fillStyle='#fff';ctx.fillRect(0,0,canvas.width,canvas.height);ctx.drawImage(bitmap,0,0,canvas.width,canvas.height);bitmap.close()
      const image=canvas.toDataURL('image/jpeg',0.8)
      if(image.length>680000)throw new Error('รูปมีรายละเอียดมากเกินไป กรุณาย่อรูปแล้วลองใหม่')
      images.push(image)
    }
    f.email_result.images.push(...images)
  } catch(e){toast((e as Error).message,'error')}
  finally{readingResultImages.value=false;input.value=''}
}

function fill(t: Ticket) {
  ticket.value = t
  selectedApprover.value = t.approval?.employee_id ?? ''
  syncCompletionSelects(t)
  Object.assign(f, {
    status: t.status,
    priority: t.priority,
    assigned_to: t.assigned_to ?? '',
    resolution: t.resolution ?? '',
    email_result: structuredClone(t.email_result || {created:t.status==='done',assigned_email:'',images:[]}),
    fix_method: t.fix_method ?? '',
    outsource_vendor: t.outsource_vendor ?? '',
    note: '',
    note_public: true,
    purchase_fields: {...(t.purchase_fields||{vendor:'',vendor_phone:'',quotation:'',quotation_date:'',amount:'',vat:''})},
  })
}

watch(
  () => props.id,
  async (id) => {
    error.value = ''
    borrowNote.value = ''
    try {
      const loaded = await api.get<Ticket>(`/admin/tickets/${id}`)
      fill(loaded)
      if (loaded.status === 'new') markTicketRead(id)
      markSignaturesRead(id)
    } catch (e) {
      error.value = (e as Error).message
    }
  },
  { immediate: true },
)

// มีผู้ลงนามใบนี้ขณะเปิดหน้าค้างไว้ (กระดิ่งแจ้งเข้ามา) → โหลดข้อมูลใหม่โดยไม่ทิ้งข้อความที่กำลังแก้ แล้วถือว่าเห็นแล้ว
const signedHere = computed(() => signedNotices.value.filter((n) => n.ticket_id === props.id).map((n) => n.id).join(','))
// ลายเซ็นที่เข้ามาระหว่างเปิดหน้านี้ถูกมาร์คอ่านทันที ตัวเลขบนกระดิ่งจึงไม่ค้าง → แสดงแถบนี้ค้างไว้จนกว่าจะกดปิด
const arrivedSigned = ref<SignatureNotice[]>([])
watch(() => props.id, () => { arrivedSigned.value = [] })
watch(signedHere, async (ids) => {
  const id = props.id
  if (!ids || ticket.value?.id !== id) return
  const seen = new Set(arrivedSigned.value.map((n) => n.id))
  const arrived = signedNotices.value.filter((n) => n.ticket_id === id && !seen.has(n.id))
  arrivedSigned.value = [...arrived, ...arrivedSigned.value]
  try {
    const updated = await api.get<Ticket>(`/admin/tickets/${id}`)
    if (props.id === id && ticket.value?.id === id) applyPurchaseUpdate(updated, true)
  } catch { /* โหลดไม่สำเร็จ ข้อมูลเดิมยังอยู่ */ }
  markSignaturesRead(id)
})
api.get<AdminRow[]>('/admin/admins').then((a) => (admins.value = a))
api.get<Approver[]>('/approvers').then((a) => (approvers.value = a)).catch(() => {})

async function save(overrides: Partial<typeof f> = {}) {
  if(purchaseBusy.value||borrowDeciding.value||readingResultImages.value)return
  Object.assign(f, overrides)
  saving.value = true
  errors.value = {}
  try {
    const body = {
      status: f.status,
      priority: f.priority,
      assigned_to: f.assigned_to === '' ? null : Number(f.assigned_to),
      resolution: f.resolution,
      ...(ticket.value?.type==='email'?{email_result:f.email_result}:{}),
      fix_method: f.fix_method || null,
      outsource_vendor: f.outsource_vendor,
      note: f.note,
      note_public: f.note_public,
      ...(ticket.value?.type==='purchase'?{purchase_fields:f.purchase_fields,work_revision:ticket.value.completion_revision}:{}),
    }
    const before=ticket.value?.purchase_approvals
    const updated=await api.patch<Ticket>(`/admin/tickets/${props.id}`, body)
    fill(updated)
    // Starting work on a purchase e-mails the default ผอ./ผจก. and ผู้ช่วยกรรมการผู้จัดการ automatically.
    const auto=(['director','md'] as const).filter(r=>!before?.[r]&&updated.purchase_approvals?.[r]).map(r=>updated.purchase_approvals![r])
    if(auto.length){
      const failed=auto.filter(a=>a!.mail_status!=='sent')
      toast(failed.length?'บันทึกแล้ว แต่ส่งอีเมลขอลงนามบางตำแหน่งไม่สำเร็จ กรุณากดส่งใหม่ในส่วนลายเซ็นจัดซื้อ':`บันทึกแล้ว · ส่งอีเมลขอลงนามอัตโนมัติถึง ${auto.map(a=>a!.approver_name).join(', ')}`,failed.length?'error':'ok',6000)
    } else toast('บันทึกแล้ว')
  } catch (e) {
    if (e instanceof ApiError) errors.value = e.errors
    toast((e as Error).message, 'error')
    if (ticket.value) f.status = overrides.status ? ticket.value.status : f.status
  } finally {
    saving.value = false
  }
}

function applyPurchaseUpdate(t:Ticket,preserveDraft=false){
  if(f.status===ticket.value?.status)f.status=t.status
  ticket.value=t
  if(!preserveDraft){f.resolution=t.resolution||'';f.purchase_fields={...(t.purchase_fields||{vendor:'',vendor_phone:'',quotation:'',quotation_date:'',amount:'',vat:''})}}
}

// ปุ่มลัดตามสถานะปัจจุบัน
const approvalBlocked = computed(() => (!!ticket.value?.approval && ticket.value.approval.status !== 'approved') || (ticket.value?.type==='borrow'&&ticket.value.borrow_approval?.status!=='approved'))
const quick = computed(() => {
  if (approvalBlocked.value) return []
  const s = ticket.value?.status
  const list: { label: string; status: TicketStatus; cls: string }[] = []
  if (s === 'new') list.push({ label: 'รับเรื่อง', status: 'accepted', cls: 'btn-primary' })
  if (s === 'new' || s === 'accepted' || s === 'waiting') list.push({ label: 'เริ่มดำเนินการ', status: 'in_progress', cls: s === 'new' ? 'btn-secondary' : 'btn-primary' })
  if (ticket.value?.completion_required && completionApproved.value && !['done','rejected','cancelled'].includes(s || '')) list.push({ label: 'ปิดงานเป็นเสร็จสิ้น', status: 'done', cls: 'btn-primary' })
  return list
})

// FM-IT-003 ผอ./ผจก. sign-off: optional, never blocks closing, may be requested after done.
const repairSignoff = computed(() => ticket.value?.type === 'repair')
const isClosed = computed(() => ['done', 'rejected', 'cancelled'].includes(ticket.value?.status ?? ''))
const borrowItems=computed<BorrowItem[]>(()=>{
  if(ticket.value?.type!=='borrow')return []
  const d=ticket.value.details
  return Array.isArray(d.borrow_items)?d.borrow_items as BorrowItem[]:[{device_kind:d.device_kind as BorrowItem['device_kind'],item:String(d.item||''),quantity:Number(d.quantity||1)}]
})

/** แปลง details (JSON) เป็นรายการ ป้ายกำกับ → ค่า สำหรับแสดงผล */
const detailRows = computed(() => {
  const t = ticket.value
  if (!t || !meta.value) return []
  const d = t.details as Record<string, string | string[] | number | boolean | null>
  const m = meta.value
  const rows: [string, string | null | undefined][] = []
  const list = (keys: unknown, map: Record<string, string>) => (Array.isArray(keys) ? keys.map((k) => map[k] ?? k).join(', ') : null)
  switch (t.type) {
    case 'repair':
      rows.push(['ประเภทงาน', d.job_type === 'general' ? 'งานทั่วไป' : 'งานซ่อม'], ['อุปกรณ์ที่เสีย', d.equipment as string], ['วันเวลาที่พบปัญหา', fmtDateTime(d.found_at as string)])
      break
    case 'service':
      rows.push(
        ['ตำแหน่ง', d.position as string],
        ['อุปกรณ์', m.device_kinds[d.device_kind as string]],
        ['ต้องการให้ดำเนินการ', list(d.actions, m.service_actions)],
        ['OS / โปรแกรม', d.os_target as string],
        ['อื่นๆ', d.other_text as string],
        ['ผู้อนุมัติ', d.approver_name as string],
      )
      break
    case 'email':
      rows.push(
        ['ชื่อ-นามสกุล (ไทย)', d.name_th as string],
        ['ชื่อ-นามสกุล (อังกฤษ)', d.name_en as string],
        ['ตำแหน่ง', d.position as string],
        ['บริษัท', m.email_companies[d.company as string]],
        ['E-mail ที่ต้องการ', d.desired_email ? emailAddress(d.desired_email as string) : null],
        ['ผู้อนุมัติ', d.approver_name as string],
      )
      break
    case 'borrow':
      rows.push(
        ['รายการอุปกรณ์', `${borrowItems.value.length} รายการ`],
        ['วันที่เริ่มใช้', fmtDate(d.start_date as string)],
        ['วันที่คืน', d.end_date ? fmtDate(d.end_date as string) : null],
      )
      break
    case 'purchase':
      rows.push(
        ['ตำแหน่ง', d.position as string],
        ['ความต้องการ', d.urgent ? 'ด่วน' : 'ไม่ด่วน'],
        ['ต้องการภายใน', d.need_by ? fmtDate(d.need_by as string) : null],
        ['ประเภทอุปกรณ์ / จำนวน', purchaseItemLabels(d.items, d.item_quantities, d.item_details, d.item_other).join(', ') || null],
        ['CPU', d.spec_cpu as string],
        ['RAM', d.spec_ram as string],
        ['SSD/HDD', d.spec_storage as string],
        ['ขนาดจอ', d.spec_display as string],
        ['สเปกอื่นๆ', d.spec_other as string],
      )
      break
  }
  return rows.filter(([, v]) => v !== null && v !== undefined && v !== '' && v !== '-')
})

const servicePrint = ref<InstanceType<typeof ServiceRequestPrint> | null>(null)
const purchasePrint = ref<InstanceType<typeof DocumentPrint> | null>(null)
const purchaseDocument = computed(()=>ticket.value?.type==='purchase'?purchasePrintDocument(ticket.value):ticket.value?.type==='email'&&ticket.value.print_form?emailPrintDocument(ticket.value):null)
const approvalLabel = computed(()=>ticket.value?.type==='purchase'?'ผู้มีอำนาจอนุมัติต้นสังกัด (หน./ผจก.)':'หัวหน้าฝ่าย / ผู้อนุมัติ')
async function printForm() {
  await servicePrint.value?.prepare()
  await purchasePrint.value?.prepare()
  await signaturesReady()
  await nextTick()
  await Promise.all(Array.from(document.querySelectorAll<HTMLImageElement>('img')).map(img => img.decode().catch(() => {})))
  window.print()
}

const signatures = computed(() =>
  ticket.value?.type === 'repair'
    // FM-IT-003: requester signs at submission; acceptance after repair stays a separate slot as on the paper form.
    ? ['ผู้แจ้งซ่อม', 'เจ้าหน้าที่ฝ่ายเทคโนโลยีสารสนเทศ', 'ผู้แจ้งซ่อม / ผู้ตรวจรับงาน', 'ผอ./ผจก. ฝ่ายสนับสนุนและติดตั้ง']
    : ticket.value?.type === 'service'
    ? ['ผู้ร้องขอ', 'หัวหน้าฝ่าย / ผู้อนุมัติ', 'เจ้าหน้าที่เทคโนโลยีสารสนเทศ', 'ผอ./ผจก. ฝ่ายสนับสนุนและติดตั้ง', 'ผู้ช่วยกรรมการผู้จัดการ']
    : ['ผู้ร้องขอ', 'หัวหน้าฝ่าย / ผู้อนุมัติ', 'เจ้าหน้าที่ฝ่ายเทคโนโลยีสารสนเทศ'],
)
</script>

<template>
  <p v-if="error" class="rounded-xl bg-red-50 dark:bg-red-900/40 p-4 text-red-700 dark:text-red-300">{{ error }}</p>
  <div v-else-if="!ticket" class="card h-64 animate-pulse" />

  <template v-else>
    <div class="flex flex-wrap items-center gap-3 no-print">
      <RouterLink :to="{ name: 'tickets' }" class="btn-ghost -ml-2 p-2" aria-label="กลับ"><Icon name="back" /></RouterLink>
      <span :class="['grid size-10 place-items-center rounded-xl', typeInfo[ticket.type].tone]"><Icon :name="typeInfo[ticket.type].icon" /></span>
      <div class="min-w-0 flex-1">
        <p class="font-mono text-sm text-slate-500 dark:text-slate-400">{{ ticket.ticket_no }} · {{ meta?.ticket_types[ticket.type].label }}</p>
        <h1 class="text-xl font-bold">{{ ticket.title }}</h1>
      </div>
      <div class="flex w-full items-center justify-end gap-3 sm:w-auto">
        <StatusBadge :status="ticket.status" />
        <button v-if="ticket.type!=='borrow'" class="btn-secondary" @click="printForm"><Icon name="printer" :size="16" /> พิมพ์ฟอร์ม</button>
        <RouterLink v-if="ticket.type!=='borrow'" :to="{name:'document-new',query:{form:meta?.ticket_types[ticket.type].form,ticket:String(ticket.id)}}" class="btn-secondary">จัดทำเอกสาร FM-IT</RouterLink>
        <RouterLink v-else-if="ticket.borrow_approval?.document_id" :to="{name:'document-detail',params:{id:ticket.borrow_approval.document_id}}" class="btn-secondary">เปิดบันทึก / พิมพ์ FM-IT-008</RouterLink>
      </div>
    </div>

    <div v-if="arrivedSigned.length" role="status" class="no-print mt-4 flex items-start gap-3 rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm dark:border-emerald-800 dark:bg-emerald-900/30">
      <Icon name="bell" :size="18" class="mt-0.5 shrink-0 text-emerald-700 dark:text-emerald-300" />
      <ul class="min-w-0 flex-1 space-y-1">
        <li v-for="n in arrivedSigned" :key="n.id" :class="n.status==='approved'?'text-emerald-800 dark:text-emerald-200':'text-red-700 dark:text-red-300'">
          <span class="font-semibold">{{ n.approver_name }}</span> ({{ n.role }}) {{ n.status==='approved'?'ลงนามแล้ว':'ไม่อนุมัติ' }} · {{ fmtDateTime(n.signed_at) }}
        </li>
      </ul>
      <button type="button" class="btn-ghost -m-1 shrink-0 p-1" aria-label="ปิดการแจ้งเตือนลงนาม" @click="arrivedSigned=[]"><Icon name="x" :size="16" /></button>
    </div>

    <div class="mt-6 grid gap-6 lg:grid-cols-3 no-print">
      <div class="min-w-0 space-y-6 lg:col-span-2">
        <section class="card p-5">
          <h2 class="font-semibold">รายละเอียด</h2>
          <p class="mt-3 whitespace-pre-line text-slate-800 dark:text-slate-200">{{ ticket.description }}</p>
          <div v-if="ticket.type==='borrow'" class="table-wrap mt-4"><table class="table"><thead><tr><th>#</th><th>ประเภท</th><th>อุปกรณ์ที่ขอเบิก–ยืม</th><th>จำนวน</th></tr></thead><tbody><tr v-for="(item,i) in borrowItems" :key="i"><td>{{i+1}}</td><td>{{item.device_kind==='notebook'?'Notebook':'อื่นๆ'}}</td><td class="whitespace-pre-wrap break-words">{{item.item}}</td><td>{{item.quantity}}</td></tr></tbody></table></div>
          <dl v-if="detailRows.length" class="mt-4 grid gap-x-6 gap-y-3 border-t border-slate-100 dark:border-slate-700 pt-4 text-sm sm:grid-cols-2">
            <div v-for="[label, value] in detailRows" :key="label">
              <dt class="text-slate-500 dark:text-slate-400">{{ label }}</dt>
              <dd class="font-medium">{{ value }}</dd>
            </div>
          </dl>
          <a v-if="ticket.has_pdf" class="btn-secondary mt-4" :href="photoUrl(ticket.id)" :download="`${ticket.ticket_no}.pdf`">
            <Icon name="download" :size="18" /> ดาวน์โหลดไฟล์แนบ PDF
          </a>
          <button v-else-if="ticket.has_photo" class="mt-4 block" @click="photoOpen = true">
            <img :src="photoUrl(ticket.id)" alt="รูปที่แนบ" class="max-h-56 rounded-xl border border-slate-200" />
          </button>
          <RequestEditControls v-if="ticket.type==='purchase'||ticket.type==='borrow'" :key="ticket.id" :ticket="ticket" :busy="saving||purchaseBusy||sendingCompletion||borrowDeciding" @updated="applyPurchaseUpdate" @busy="purchaseBusy=$event" />
        </section>
        <section v-if="ticket.status==='done'||ticket.nas_archive" class="card space-y-3 p-5">
          <h2 class="font-semibold">ไฟล์เอกสารบน NAS</h2><p class="font-medium">{{archiveLabels[ticket.nas_archive?.status||'']||'ยังไม่ได้เข้าคิวส่งเอกสาร'}}</p>
          <p v-if="ticket.nas_archive?.filename" class="break-all font-mono text-sm">{{ticket.nas_archive.relative_path||ticket.nas_archive.filename}}</p><p v-if="ticket.nas_archive?.sent_at" class="text-sm text-slate-500 dark:text-slate-400">ส่งเมื่อ {{fmtDateTime(ticket.nas_archive.sent_at)}}</p>
          <p v-if="ticket.nas_archive?.last_error" class="text-sm text-red-700 dark:text-red-300">{{ticket.nas_archive.last_error}}</p>
          <p v-if="ticket.nas_archive&&['pending','failed'].includes(ticket.nas_archive.status)" class="text-sm text-slate-500 dark:text-slate-400">ระบบส่งเอกสารอัตโนมัติและลองใหม่เมื่อเชื่อมต่อไม่ได้ การปิดงานถูกบันทึกแล้ว</p>
          <div class="flex flex-wrap gap-3"><button class="btn-secondary" :disabled="archiveBusy" @click="refreshArchive()">ตรวจสถานะการส่ง</button><button v-if="ticket.status==='done'&&(!ticket.nas_archive||['failed','obsolete'].includes(ticket.nas_archive.status))" class="btn-secondary" :disabled="archiveBusy" @click="refreshArchive(true)">ส่งเอกสารไป NAS ปัจจุบันอีกครั้ง</button><RouterLink to="/admin/nas" class="btn-ghost">ตั้งค่า Map NAS</RouterLink></div>
        </section>
        <section v-if="ticket.type==='borrow'&&ticket.borrow_approval" class="card space-y-3 p-5">
          <h2 class="font-semibold">Admin IT Hub อนุมัติการเบิก–ยืม</h2>
          <p class="font-medium text-brand-700 dark:text-brand-300">{{ticket.status==='cancelled'?'ยกเลิกคำขอแล้ว':{pending:'รอ Admin IT Hub อนุมัติ',approved:'อนุมัติและเพิ่มเข้าบันทึกแล้ว',rejected:'ไม่อนุมัติ'}[ticket.borrow_approval.status]}}</p>
          <template v-if="ticket.borrow_approval.status==='pending'&&!isClosed">
            <p class="text-sm text-slate-600 dark:text-slate-300">ตรวจสอบผู้ยืม อุปกรณ์ จำนวน และช่วงเวลา เมื่ออนุมัติระบบจะเพิ่มเข้าบันทึก FM-IT-008 โดยอัตโนมัติ</p>
            <label for="borrow-decision-note" class="label">หมายเหตุ / เหตุผลที่ไม่อนุมัติ (ผู้ร้องขอเห็น)</label>
            <textarea id="borrow-decision-note" v-model="borrowNote" class="input" rows="3" maxlength="2000" />
            <div class="flex flex-wrap gap-3"><button class="btn-primary" :disabled="borrowDeciding||saving||purchaseBusy" @click="decideBorrow('approved')">{{borrowDeciding?'กำลังบันทึก...':'อนุมัติและเพิ่มเข้าบันทึก FM-IT-008'}}</button><button class="btn-secondary text-red-700 dark:text-red-300" :disabled="borrowDeciding||saving||purchaseBusy||!borrowNote.trim()" @click="decideBorrow('rejected')">ไม่อนุมัติการเบิก–ยืม</button></div>
            <p class="text-xs text-slate-500 dark:text-slate-400">หากไม่อนุมัติ กรุณาระบุเหตุผล คำขอนี้จะไม่เข้าบันทึก</p>
          </template>
          <template v-else>
            <p v-if="ticket.borrow_approval.admin_name" class="text-sm">ผู้พิจารณา {{ticket.borrow_approval.admin_name}} · {{fmtDateTime(ticket.borrow_approval.decided_at)}}</p>
            <p v-if="ticket.borrow_approval.decision_note" class="whitespace-pre-wrap text-sm">{{ticket.borrow_approval.decision_note}}</p>
            <RouterLink v-if="ticket.borrow_approval.document_id" :to="{name:'document-detail',params:{id:ticket.borrow_approval.document_id}}" class="inline-block text-sm font-medium text-brand-700 dark:text-brand-300">{{ticket.borrow_approval.document_no}} · เปิดบันทึกเพื่อจัดการคืนอุปกรณ์</RouterLink>
          </template>
        </section>
        <section v-if="ticket.approval" class="card space-y-3 p-5">
          <h2 class="font-semibold">{{approvalLabel}}</h2>
          <p>{{ ticket.approval.approver_name }} · {{ ticket.approval.approver_email }}</p>
          <p class="text-sm text-slate-500 dark:text-slate-400">{{ ticket.approval.approver_company }} · {{ ticket.approval.approver_department }}</p>
          <p class="font-medium text-brand-700 dark:text-brand-300">{{ { pending: 'รอการลงนามอนุมัติ', approved: 'ลงนามอนุมัติแล้ว', rejected: 'ไม่อนุมัติ' }[ticket.approval.status] }}</p>
          <template v-if="ticket.approval.status === 'pending'">
            <p class="text-sm">อีเมล: {{ { pending: 'รอส่ง', sent: 'ส่งแล้ว', failed: 'ส่งไม่สำเร็จ' }[ticket.approval.mail_status] }}<span v-if="ticket.approval.mail_sent_at"> · {{ fmtDateTime(ticket.approval.mail_sent_at) }}</span></p>
            <p v-if="ticket.approval.mail_error" class="text-sm text-red-700 dark:text-red-300">{{ ticket.approval.mail_error }}</p>
            <p v-if="ticket.approval.expires_at" class="text-xs text-slate-500 dark:text-slate-400">ลิงก์หมดอายุ {{ fmtDateTime(ticket.approval.expires_at) }}</p>
            <label for="resend_approver" class="label">ผู้รับอีเมลขอลงนามใหม่</label>
            <select id="resend_approver" v-model="selectedApprover" class="input">
              <option value="">ใช้ผู้อนุมัติเดิม</option>
              <option v-for="a in approvers" :key="a.id" :value="a.id">{{ a.full_name }} · {{ a.department || '—' }} · {{ (a.companies || [a.company]).join(' / ') }}</option>
            </select>
            <button v-if="!['done','rejected','cancelled'].includes(ticket.status)" class="btn-secondary" :disabled="sendingApproval" @click="resendApproval">{{ sendingApproval ? 'กำลังส่ง...' : 'ส่งอีเมลขอลงนามใหม่' }}</button>
          </template>
          <template v-else>
            <SignatureImage v-if="ticket.approval.signature_data" :src="ticket.approval.signature_data" alt="ลายเซ็นผู้อนุมัติ" class="bg-white rounded h-24 max-w-full object-contain" />
            <p class="text-sm">ลงนามเมื่อ {{ fmtDateTime(ticket.approval.signed_at) }}</p>
            <p v-if="ticket.approval.decision_note" class="whitespace-pre-wrap text-sm">หมายเหตุ: {{ ticket.approval.decision_note }}</p>
          </template>
        </section>
        <section v-if="ticket.type === 'email' && (ticket.email_manager_approval || !['rejected','cancelled'].includes(ticket.status))" class="card space-y-3 p-5">
          <h2 class="font-semibold">ผู้จัดการฝ่าย</h2>
          <p class="text-sm text-slate-600 dark:text-slate-300">ไม่บังคับ — เลือกผู้จัดการฝ่ายแล้วส่งอีเมลขอลายเซ็นได้ทุกเมื่อ (ลงนามหลังปิดงานได้) ไม่ขวางการเริ่มหรือปิดงาน</p>
          <template v-if="ticket.email_manager_approval">
            <p>{{ ticket.email_manager_approval.approver_name }} · {{ ticket.email_manager_approval.approver_email }}</p>
            <p class="font-medium text-brand-700 dark:text-brand-300">{{ { pending: 'รอผู้จัดการฝ่ายลงนาม', approved: 'ลงนามแล้ว', rejected: 'ไม่อนุมัติ — ส่งขอใหม่ได้' }[ticket.email_manager_approval.status] }}</p>
            <template v-if="ticket.email_manager_approval.status === 'pending'">
              <p class="text-sm">อีเมล: {{ { pending: 'รอส่ง', sent: 'ส่งแล้ว', failed: 'ส่งไม่สำเร็จ' }[ticket.email_manager_approval.mail_status] }}<span v-if="ticket.email_manager_approval.mail_sent_at"> · {{ fmtDateTime(ticket.email_manager_approval.mail_sent_at) }}</span></p>
              <p v-if="ticket.email_manager_approval.mail_error" class="text-sm text-red-700 dark:text-red-300">{{ ticket.email_manager_approval.mail_error }}</p>
              <p v-if="ticket.email_manager_approval.expires_at" class="text-xs text-slate-500 dark:text-slate-400">ลิงก์หมดอายุ {{ fmtDateTime(ticket.email_manager_approval.expires_at) }}</p>
            </template>
            <template v-else>
              <SignatureImage v-if="ticket.email_manager_approval.signature_data" :src="ticket.email_manager_approval.signature_data" alt="ลายเซ็นผู้จัดการฝ่าย" class="bg-white rounded h-24 max-w-full object-contain" />
              <p class="text-sm">ลงนามเมื่อ {{ fmtDateTime(ticket.email_manager_approval.signed_at) }}</p>
              <p v-if="ticket.email_manager_approval.decision_note" class="whitespace-pre-wrap text-sm">หมายเหตุ: {{ ticket.email_manager_approval.decision_note }}</p>
            </template>
          </template>
          <template v-if="ticket.email_manager_approval?.status !== 'approved' && !['rejected','cancelled'].includes(ticket.status)">
            <label for="manager_approver" class="label">{{ ticket.email_manager_approval?.status === 'pending' ? 'ผู้รับอีเมลขอลงนามใหม่' : 'ผู้จัดการฝ่าย' }}</label>
            <select id="manager_approver" v-model="selectedManager" class="input" :disabled="sendingManager">
              <option value="" disabled>เลือกผู้จัดการฝ่าย</option>
              <option v-for="a in approvers" :key="a.id" :value="a.id">{{ a.full_name }} · {{ a.department || '—' }} · {{ (a.companies || [a.company]).join(' / ') }}</option>
            </select>
            <button class="btn-secondary" :disabled="sendingManager || !selectedManager" @click="requestManager">{{ sendingManager ? 'กำลังส่ง...' : ticket.email_manager_approval?.status === 'pending' ? 'ส่งอีเมลขอลงนามใหม่' : 'ส่งอีเมลขอลายเซ็นผู้จัดการฝ่าย' }}</button>
          </template>
        </section>
        <section v-if="(ticket.completion_required && (!isClosed || ticket.completion_approval)) || (repairSignoff && (ticket.status === 'done' || !isClosed || ticket.completion_approval))" class="card space-y-3 p-5">
          <h2 class="font-semibold">{{ repairSignoff ? 'ผอ./ผจก. ลงนามรับรองผลงานซ่อม' : completionRoles.length > 1 ? 'ผอ./ผจก. และผู้ช่วยกรรมการผู้จัดการ รับรองผลก่อนปิดงาน' : 'ผอ./ผจก. ฝ่ายสนับสนุนและติดตั้ง รับรองผลก่อนปิดงาน' }}</h2>
          <p v-if="approvalBlocked" class="text-sm text-amber-800 dark:text-amber-300">รอหัวหน้าฝ่ายลงนามอนุมัติก่อนขอรับรองผลการดำเนินการ</p>
          <p v-else-if="repairSignoff" class="text-sm text-slate-600 dark:text-slate-300">กรอกรายละเอียดการแก้ปัญหา เลือกผู้รับรอง แล้วส่งอีเมลขอลายเซ็น ไม่บังคับ — ปิดงานได้โดยไม่ต้องรอ และลงนามหลังปิดงานได้</p>
          <p v-else-if="completionRoles.length > 1" class="text-sm text-slate-600 dark:text-slate-300">กรอกผลการดำเนินการ เลือกผู้รับรองทั้งสองตำแหน่ง แล้วส่งอีเมลขอลายเซ็นพร้อมกัน เมื่อลงนามรับรองผลครบทั้งสองตำแหน่งแล้ว IT จึงปิดงานเป็นเสร็จสิ้นได้</p>
          <p v-else class="text-sm text-slate-600 dark:text-slate-300">กรอกผลการดำเนินการ เลือกผู้รับรอง แล้วส่งอีเมลขอลายเซ็น เมื่อ ผอ./ผจก. ลงนามรับรองผลแล้ว IT จึงปิดงานเป็นเสร็จสิ้นได้</p>
          <div v-for="r in completionRoles" :key="r.key" class="space-y-2" :class="completionRoles.length > 1 ? 'border-t border-slate-200 pt-3 first-of-type:border-t-0 first-of-type:pt-0 dark:border-slate-700' : ''">
            <h3 v-if="completionRoles.length > 1" class="font-medium">{{ r.label }}</h3>
            <template v-if="r.a">
              <p class="font-medium">{{ r.a.approver_name }} · {{ r.a.approver_email }}</p>
              <p v-if="!r.current" class="rounded-lg bg-amber-50 dark:bg-amber-900/40 p-3 text-sm text-amber-800 dark:text-amber-300">ผลการดำเนินการมีการแก้ไข ต้องส่งขอลายเซ็นรับรองใหม่{{ repairSignoff ? '' : 'ก่อนปิดงาน' }}</p>
              <p v-else class="font-medium text-brand-700 dark:text-brand-300">{{ {pending:`รอ ${r.key === 'completion_md' ? 'ผู้ช่วยกรรมการผู้จัดการ' : 'ผอ./ผจก.'} ลงนามรับรองผล`,approved:repairSignoff||completionRoles.length > 1?'ลงนามรับรองผลแล้ว':'ลงนามรับรองผลแล้ว พร้อมปิดงาน',rejected:'ไม่รับรองผล กรุณาตรวจสอบและส่งใหม่'}[r.a.status] }}</p>
              <p v-if="r.a.mail_status === 'failed'" class="text-sm text-red-700 dark:text-red-300">{{ r.a.mail_error }}</p>
              <p v-else-if="r.a.mail_sent_at && r.a.status === 'pending'" class="text-xs text-slate-500 dark:text-slate-400">ส่งอีเมลเมื่อ {{ fmtDateTime(r.a.mail_sent_at) }} · ลิงก์หมดอายุ {{ fmtDateTime(r.a.expires_at) }}</p>
              <SignatureImage v-if="r.a.signature_data" :src="r.a.signature_data" :alt="`ลายเซ็น ${r.label}`" class="bg-white rounded h-24 max-w-full object-contain" />
              <p v-if="r.a.signed_at" class="text-sm">ลงนามเมื่อ {{ fmtDateTime(r.a.signed_at) }}</p>
              <p v-if="r.a.decision_note" class="whitespace-pre-wrap text-sm">หมายเหตุ: {{ r.a.decision_note }}</p>
              <details class="text-sm"><summary class="cursor-pointer text-slate-500 dark:text-slate-400">ผลที่ส่งขอรับรอง</summary><p class="mt-2 whitespace-pre-wrap">{{ r.a.resolution_snapshot }}</p></details>
            </template>
            <template v-if="(!isClosed || (repairSignoff && ticket.status === 'done')) && !r.signed">
              <label :for="`approver_${r.key}`" class="label">{{ r.a ? `เปลี่ยนผู้รับอีเมล ${r.label}` : `${r.label} ผู้รับรองผล` }}</label>
              <select :id="`approver_${r.key}`" v-model="r.select.value" class="input" :disabled="approvalBlocked || sendingCompletion">
                <option value="" disabled>เลือกผู้รับรองผล</option>
                <option v-for="a in approvers" :key="a.id" :value="a.id">{{ a.full_name }} · {{ a.department || '—' }} · {{ (a.companies || [a.company]).join(' / ') }}</option>
              </select>
              <p v-if="errors[r.key === 'completion_md' ? 'md_approver_id' : 'approver_id']" class="field-error">{{ errors[r.key === 'completion_md' ? 'md_approver_id' : 'approver_id'] }}</p>
              <button v-if="r.pending" class="btn-secondary" :disabled="approvalBlocked || sendingCompletion || saving || !r.select.value" @click="requestCompletion([r.key])">{{ sendingCompletion ? 'กำลังส่ง...' : 'ส่งอีเมลขอลายเซ็นใหม่' }}</button>
            </template>
          </div>
          <template v-if="(!isClosed || (repairSignoff && ticket.status === 'done')) && completionToRequest.length">
            <p v-if="!f.resolution.trim()" class="text-xs text-slate-500 dark:text-slate-400">กรุณากรอกช่อง “ผลการดำเนินการ” ก่อนส่งขอลายเซ็น</p>
            <button class="btn-primary" :disabled="approvalBlocked || sendingCompletion || saving || completionToRequest.some(r => !r.select.value) || !f.resolution.trim()" @click="requestCompletion()">{{ sendingCompletion ? 'กำลังส่ง...' : `บันทึกผลและขอลายเซ็น ${completionToRequest.map(r => r.key === 'completion_md' ? 'ผู้ช่วยกรรมการผู้จัดการ' : 'ผอ./ผจก.').join(' และ ')}` }}</button>
          </template>
          <button class="btn-secondary" :disabled="refreshing || sendingCompletion || saving" @click="refreshApproval">{{ refreshing ? 'กำลังตรวจสอบ...' : 'ตรวจสถานะลายเซ็น' }}</button>
        </section>
        <PurchaseSignatures v-if="ticket.type==='purchase'" v-model="f.purchase_fields" :ticket="ticket" :resolution="f.resolution" :approvers="approvers" :own-signature-available="ownSignatureAvailable" :busy="saving||sendingCompletion" @updated="applyPurchaseUpdate" @busy="purchaseBusy=$event" />
        <section v-else-if="ticket.type!=='borrow'" class="card space-y-3 p-5">
          <h2 class="font-semibold">เจ้าหน้าที่เทคโนโลยีสารสนเทศ</h2>
          <template v-if="ticket.it_signature">
            <SignatureImage :src="ticket.it_signature.signature_data" alt="ลายเซ็นเจ้าหน้าที่ IT" class="bg-white rounded h-24 max-w-full object-contain" />
            <p class="font-medium">{{ ticket.it_signature.signer_name }}</p>
            <p class="text-sm text-slate-500 dark:text-slate-400">ลงนามเมื่อ {{ fmtDateTime(ticket.it_signature.signed_at) }}</p>
          </template>
          <template v-else>
            <p class="text-sm text-slate-600 dark:text-slate-300">ระบบใช้ลายเซ็นประจำบัญชีของเจ้าหน้าที่ที่ส่งผลดำเนินการหรือปิดงาน และบันทึกไว้ในเอกสารของใบงานนี้</p>
            <RouterLink to="/admin/admins" class="inline-block text-sm font-medium text-brand-700 dark:text-brand-300">{{ ownSignatureAvailable ? 'จัดการลายเซ็นในหน้าผู้ดูแลระบบ' : 'เพิ่มลายเซ็นของฉันในหน้าผู้ดูแลระบบ' }}</RouterLink>
            <p v-if="((ticket.resolution || '') !== f.resolution.trim() || emailResultDirty) || !ticket.resolution" class="text-xs text-slate-500 dark:text-slate-400">กรุณาบันทึกผลการดำเนินการก่อนลงนามในใบงานนี้</p>
            <button v-if="ownSignatureAvailable && !['rejected','cancelled'].includes(ticket.status)" class="btn-secondary" :disabled="signingIt || saving || sendingCompletion || approvalBlocked || !ticket.resolution || ((ticket.resolution || '') !== f.resolution.trim() || emailResultDirty)" @click="signIt">{{ signingIt ? 'กำลังลงนาม...' : 'ลงนามเจ้าหน้าที่ IT ด้วยลายเซ็นของฉัน' }}</button>
          </template>
        </section>

        <section class="card p-5">
          <h2 class="font-semibold">ไทม์ไลน์</h2>
          <ol class="mt-4 space-y-4">
            <li v-for="log in [...ticket.logs].reverse()" :key="log.id" class="flex gap-3">
              <span :class="['mt-1.5 size-2.5 shrink-0 rounded-full', log.to_status ? 'bg-brand-600' : 'bg-slate-300 dark:bg-slate-600']" />
              <div class="min-w-0 flex-1 text-sm">
                <p class="text-xs text-slate-500 dark:text-slate-400">
                  {{ fmtDateTime(log.created_at) }} · {{ log.admin_name ?? 'ผู้แจ้ง' }}
                  <span v-if="!log.is_public" class="ml-1 rounded bg-slate-100 dark:bg-slate-900 px-1.5 py-0.5 text-[11px] font-medium text-slate-600 dark:text-slate-300">ภายใน</span>
                </p>
                <p v-if="log.to_status" class="font-medium">
                  <template v-if="log.from_status">{{ meta?.ticket_statuses[log.from_status] }} → </template>{{ meta?.ticket_statuses[log.to_status] }}
                </p>
                <p v-if="log.note" class="whitespace-pre-line text-slate-700 dark:text-slate-200">{{ log.note }}</p>
              </div>
            </li>
          </ol>
        </section>
      </div>

      <div class="min-w-0 space-y-6">
        <section class="card p-5 text-sm">
          <h2 class="font-semibold">ผู้แจ้ง</h2>
          <dl class="mt-3 space-y-2">
            <div class="flex gap-2"><Icon name="user" :size="16" class="mt-0.5 text-slate-400" /><dd>{{ ticket.requester_name }}</dd></div>
            <div class="flex gap-2"><Icon name="building" :size="16" class="mt-0.5 text-slate-400" /><dd>{{ ticket.requester_dept ?? '-' }}<span class="block text-xs text-slate-500 dark:text-slate-400">{{ ticketCompany(ticket.details)?.name ?? 'ไม่ได้ระบุบริษัท (พิมพ์เป็น ' + DEFAULT_COMPANY_NAME + ')' }}<TicketCompanyEdit :key="ticket.id" :ticket="ticket" :busy="saving||purchaseBusy||sendingCompletion||borrowDeciding" @updated="applyPurchaseUpdate" @busy="purchaseBusy=$event" /></span></dd></div>
            <div v-if="ticket.requester_phone" class="flex gap-2">
              <Icon name="device" :size="16" class="mt-0.5 text-slate-400" /><a :href="`tel:${ticket.requester_phone}`" class="text-brand-700 dark:text-brand-300">{{ ticket.requester_phone }}</a>
            </div>
            <div v-if="ticket.requester_email" class="flex gap-2">
              <Icon name="mail" :size="16" class="mt-0.5 text-slate-400" /><a :href="`mailto:${ticket.requester_email}`" class="break-all text-brand-700 dark:text-brand-300">{{ ticket.requester_email }}</a>
            </div>
            <div v-if="ticket.location" class="flex gap-2"><Icon name="pin" :size="16" class="mt-0.5 text-slate-400" /><dd>{{ ticket.location }}</dd></div>
          </dl>
          <div v-if="ticket.requester_signature" class="mt-4 border-t border-slate-100 dark:border-slate-700 pt-3">
            <p class="font-medium">{{ ticket.type === 'repair' ? 'ลายเซ็นผู้แจ้งซ่อม' : 'ลายเซ็นผู้ร้องขอ' }}</p>
            <SignatureImage :src="ticket.requester_signature.signature_data" alt="ลายเซ็นผู้ร้องขอ" class="bg-white rounded h-20 max-w-full object-contain" />
            <p>{{ ticket.requester_signature.requester_name }}</p>
            <p class="text-xs text-slate-500 dark:text-slate-400">ลงนามเมื่อ {{ fmtDateTime(ticket.requester_signature.signed_at) }}</p>
          </div>
          <RouterLink v-if="ticket.asset_id" :to="{ name: 'asset-detail', params: { id: ticket.asset_id } }" class="mt-4 flex items-center gap-3 rounded-xl bg-slate-50 dark:bg-slate-900 p-3 hover:bg-slate-100 dark:hover:bg-slate-900">
            <Icon name="desktop" :size="18" class="text-slate-500 dark:text-slate-400" />
            <div class="min-w-0">
              <p class="font-mono font-semibold">{{ ticket.asset_code }}</p>
              <p class="truncate text-xs text-slate-500 dark:text-slate-400">{{ ticket.asset_model }}</p>
            </div>
          </RouterLink>
        </section>

        <section class="card p-5">
          <h2 class="font-semibold">จัดการ</h2>
          <p v-if="approvalBlocked" class="mt-3 rounded-lg bg-amber-50 dark:bg-amber-900/40 p-3 text-sm text-amber-800 dark:text-amber-300">{{ticket.type==='borrow'?'ต้องให้ Admin IT Hub อนุมัติการเบิก–ยืมก่อน ระบบจึงจะเพิ่มเข้าบันทึกและเริ่มดำเนินการได้':'ต้องได้รับการลงนามอนุมัติก่อนรับเรื่อง เริ่มดำเนินการ หรือปิดงาน'}}</p>
          <div v-if="quick.length" class="mt-3 flex gap-2">
            <button v-for="q in quick" :key="q.status" :class="[q.cls, 'flex-1']" :disabled="saving||purchaseBusy" @click="save({ status: q.status })">{{ q.label }}</button>
          </div>
          <div class="mt-4 space-y-3">
            <div>
              <label class="label" for="status">สถานะ</label>
              <select id="status" v-model="f.status" class="input">
                <option v-for="(label, k) in meta!.ticket_statuses" :key="k" :value="k" :disabled="(approvalBlocked && ['accepted','in_progress','waiting','done'].includes(k)) || (ticket.type==='borrow'&&approvalBlocked&&k==='rejected') || (k === 'done' && ticket.completion_required && !completionApproved && ticket.status !== 'done')">{{ label }}</option>
              </select>
              <p v-if="errors.status" class="field-error">{{ errors.status }}</p>
            </div>
            <div class="grid grid-cols-2 gap-3">
              <div>
                <label class="label" for="priority">ความสำคัญ</label>
                <select id="priority" v-model="f.priority" class="input">
                  <option v-for="(label, k) in meta!.ticket_priorities" :key="k" :value="k">{{ label }}</option>
                </select>
              </div>
              <div>
                <label class="label" for="assigned">ผู้รับผิดชอบ</label>
                <select id="assigned" v-model="f.assigned_to" class="input">
                  <option value="">-</option>
                  <option v-for="a in admins.filter((x) => x.is_active || x.id === ticket!.assigned_to)" :key="a.id" :value="a.id">{{ a.display_name }}</option>
                </select>
              </div>
            </div>
            <button v-if="f.assigned_to !== auth.admin?.id" type="button" class="text-xs font-medium text-brand-700 dark:text-brand-300" @click="f.assigned_to = auth.admin!.id">มอบหมายให้ฉัน</button>
            <div v-if="ticket.type === 'repair'" class="grid grid-cols-2 gap-2">
              <label class="choice py-2 text-sm"><input v-model="f.fix_method" type="radio" value="internal" /> แก้ไขภายใน</label>
              <label class="choice py-2 text-sm"><input v-model="f.fix_method" type="radio" value="outsource" /> ส่งซ่อมภายนอก</label>
            </div>
            <div v-if="f.fix_method === 'outsource'">
              <label class="label" for="vendor">ร้าน / บริษัทที่ส่งซ่อม</label>
              <input id="vendor" v-model="f.outsource_vendor" class="input" />
            </div>
            <fieldset v-if="ticket.type==='email'" class="space-y-3 border border-slate-300 dark:border-slate-600 rounded-xl p-3" :disabled="saving || sendingCompletion || readingResultImages">
              <legend class="font-semibold text-sm">ส่วนที่ 2 : สำหรับฝ่าย IT</legend>
              <label class="flex gap-2 text-sm"><input v-model="f.email_result.created" type="checkbox" /> ดำเนินการสร้าง E-mail เรียบร้อยแล้ว</label>
              <div><label class="label" for="assigned_email">E-mail ที่ได้รับ</label><input id="assigned_email" v-model="f.email_result.assigned_email" type="email" maxlength="254" class="input" placeholder="name@example.com" /></div>
              <div><label class="label" for="result_images">รูปประกอบผลการดำเนินงาน (สูงสุด 4 รูป)</label><input id="result_images" type="file" multiple accept="image/jpeg,image/png,image/webp" class="input" @change="addResultImages" /></div>
              <p class="text-xs text-slate-500">{{readingResultImages?'กำลังเตรียมรูป...':'ระบบย่อรูปให้อัตโนมัติ ข้อความและรูปจะแสดงให้ผู้แจ้งเมื่อปิดงาน'}}</p>
              <div v-for="(src,i) in f.email_result.images" :key="i" class="space-y-1"><img :src="src" :alt="`รูปผลการดำเนินงาน ${i+1}`" class="max-h-40 w-full object-contain rounded" /><button type="button" class="btn-secondary text-xs" @click="f.email_result.images.splice(i,1)">ลบรูป {{i+1}}</button></div>
            </fieldset>
            <div>
              <label class="label" for="resolution">{{ ticket.type === 'repair' ? 'รายละเอียดการแก้ปัญหา' : 'ผลการดำเนินการ' }}</label>
              <textarea id="resolution" v-model="f.resolution" rows="3" :class="['input', errors.resolution && 'input-error']" placeholder="ผู้แจ้งจะเห็นข้อความนี้เมื่อปิดงาน" />
              <p v-if="errors.resolution" class="field-error">{{ errors.resolution }}</p>
            </div>
            <div>
              <label class="label" for="note">เพิ่มบันทึก</label>
              <textarea id="note" v-model="f.note" rows="2" class="input" placeholder="เช่น รออะไหล่ 3 วัน" />
              <label class="mt-1.5 flex items-center gap-2 text-xs text-slate-600 dark:text-slate-300">
                <input v-model="f.note_public" type="checkbox" class="accent-brand-700" /> ให้ผู้แจ้งเห็นบันทึกนี้
              </label>
            </div>
            <p v-if="ticket.completion_required && !completionApproved && !isClosed" class="text-xs text-amber-800 dark:text-amber-300">{{ completionRoles.length > 1 ? 'ต้องมีลายเซ็น ผอ./ผจก. และผู้ช่วยกรรมการผู้จัดการ รับรองผลล่าสุดก่อนปิดงาน' : 'ต้องมีลายเซ็น ผอ./ผจก. รับรองผลล่าสุดก่อนปิดงาน' }}</p>
            <button class="btn-primary w-full" :disabled="saving || sendingCompletion || purchaseBusy || borrowDeciding" @click="save()">{{ saving ? 'กำลังบันทึก...' : 'บันทึก' }}</button>
            <p v-if="ticket.type === 'repair' && ticket.asset_id && !isClosed" class="text-xs text-slate-500 dark:text-slate-400">
              เมื่อปิดงานเป็น "เสร็จสิ้น" ระบบจะบันทึกประวัติซ่อม (BM) ให้อุปกรณ์อัตโนมัติ
            </p>
          </div>
          <dl class="mt-4 space-y-1 border-t border-slate-100 dark:border-slate-700 pt-3 text-xs text-slate-500 dark:text-slate-400">
            <div class="flex justify-between"><dt>แจ้งเมื่อ</dt><dd>{{ fmtDateTime(ticket.created_at) }}</dd></div>
            <div class="flex justify-between"><dt>เริ่มดำเนินการ</dt><dd>{{ fmtDateTime(ticket.started_at) }}</dd></div>
            <div class="flex justify-between"><dt>แล้วเสร็จ</dt><dd>{{ fmtDateTime(ticket.finished_at) }}</dd></div>
          </dl>
        </section>
      </div>
    </div>

    <div v-if="photoOpen" class="fixed inset-0 z-50 flex items-center justify-center bg-black/80 p-4 no-print" @click="photoOpen = false">
      <img :src="photoUrl(ticket.id)" alt="รูปที่แนบ" class="max-h-full max-w-full rounded-lg" />
    </div>

    <!-- ===== ฉบับพิมพ์ (ใช้ลงนามตามแบบฟอร์ม FM-IT) ===== -->
    <ServiceRequestPrint v-if="ticket.type === 'service'" ref="servicePrint" :ticket="ticket" />
    <DocumentPrint v-else-if="ticket.type==='purchase'&&ticket.print_form&&purchaseDocument" ref="purchasePrint" :document="purchaseDocument" :definition="ticket.print_form" :status-label="approvalBlocked?'รออนุมัติต้นสังกัด':meta?.ticket_statuses[ticket.status]" />
    <DocumentPrint v-else-if="ticket.type==='email'&&ticket.print_form&&purchaseDocument" ref="purchasePrint" :document="purchaseDocument" :definition="ticket.print_form" :status-label="ticket.status==='done'?'':approvalBlocked?'รอหัวหน้าฝ่าย / ผู้อนุมัติลงนาม':meta?.ticket_statuses[ticket.status]" />
    <article v-else class="hidden text-[13px] leading-relaxed text-black print:block">
      <header class="flex items-start justify-between border-b-2 border-black pb-2">
        <div>
          <p class="text-lg font-bold">{{ meta?.ticket_types[ticket.type].label }}</p>
          <p>{{ ticketCompany(ticket.details)?.name ?? DEFAULT_COMPANY_NAME }} · ฝ่ายเทคโนโลยีสารสนเทศ</p>
        </div>
        <div class="text-right">
          <p>เลขที่ <b class="font-mono">{{ ticket.ticket_no }}</b></p>
          <p>วันที่ {{ fmtDateTime(ticket.created_at) }}</p>
        </div>
      </header>
      <table class="mt-3 w-full border-collapse [&_td]:border [&_td]:border-black [&_td]:px-2 [&_td]:py-1">
        <tbody>
          <tr><td class="w-40 font-semibold">ผู้แจ้ง / ผู้ร้องขอ</td><td>{{ ticket.requester_name }} ({{ ticket.requester_dept }}) {{ ticket.requester_phone }}</td></tr>
          <tr v-if="ticket.asset_code"><td class="font-semibold">รหัสอุปกรณ์</td><td>{{ ticket.asset_code }} {{ ticket.asset_model }}</td></tr>
          <tr v-if="ticket.location"><td class="font-semibold">สถานที่</td><td>{{ ticket.location }}</td></tr>
          <tr v-for="[label, value] in detailRows" :key="label"><td class="font-semibold">{{ label }}</td><td>{{ value }}</td></tr>
          <template v-if="ticket.type==='borrow'"><tr v-for="(item,i) in borrowItems" :key="`borrow-${i}`"><td class="font-semibold">อุปกรณ์รายการที่ {{i+1}}</td><td>{{item.device_kind==='notebook'?'Notebook':'อื่นๆ'}} · {{item.item}} · จำนวน {{item.quantity}}</td></tr></template>
          <tr><td class="font-semibold">รายละเอียด</td><td class="whitespace-pre-line">{{ ticket.description }}</td></tr>
          <tr>
            <td class="font-semibold">ผลการดำเนินการ</td>
            <td class="h-20 whitespace-pre-line">
              <template v-if="ticket.fix_method">{{ ticket.fix_method === 'outsource' ? `ส่งซ่อมภายนอก: ${ticket.outsource_vendor ?? ''}` : 'ดำเนินการแก้ไขภายใน (ฝ่าย IT)' }}<br /></template>
              {{ ticket.resolution }}
            </td>
          </tr>
          <tr><td class="font-semibold">ระยะเวลา</td><td>เริ่ม {{ fmtDateTime(ticket.started_at) }} — แล้วเสร็จ {{ fmtDateTime(ticket.finished_at) }}</td></tr>
        </tbody>
      </table>
      <div :class="['mt-8 grid gap-x-6 gap-y-4 text-center', ticket.type === 'repair' ? 'grid-cols-2' : 'grid-cols-3']">
        <div v-for="s in signatures" :key="s" class="break-inside-avoid">
          <template v-if="s === 'ผู้ร้องขอ' || s === 'ผู้แจ้งซ่อม'">
            <SignatureImage v-if="ticket.requester_signature" :src="ticket.requester_signature.signature_data" alt="ลายเซ็นผู้ร้องขอ" class="bg-white rounded mx-auto h-16 max-w-full object-contain" />
            <p v-else class="flex h-16 items-end justify-center">.......................................................</p>
            <p class="mt-1">({{ ticket.requester_signature?.requester_name || ticket.requester_name }})</p>
            <p class="mt-1 font-semibold">{{ s }}</p>
            <p v-if="ticket.requester_signature">ลงนาม · {{ fmtDateTime(ticket.requester_signature.signed_at) }}</p>
            <p v-else class="mt-1">วันที่ ......../......../........</p>
          </template>
          <template v-else-if="s === 'หัวหน้าฝ่าย / ผู้อนุมัติ' && ticket.approval?.signature_data">
            <SignatureImage :src="ticket.approval.signature_data" alt="ลายเซ็นผู้อนุมัติ" class="bg-white rounded mx-auto h-16 max-w-full object-contain" />
            <p>({{ ticket.approval.approver_name }})</p>
            <p class="mt-1 font-semibold">{{ s }}</p>
            <p>{{ ticket.approval.status === 'approved' ? 'อนุมัติ' : 'ไม่อนุมัติ' }} · {{ fmtDateTime(ticket.approval.signed_at) }}</p>
          </template>
          <template v-else-if="s === 'ผอ./ผจก. ฝ่ายสนับสนุนและติดตั้ง' && ticket.completion_approval_current && ticket.completion_approval?.signature_data">
            <SignatureImage :src="ticket.completion_approval.signature_data" alt="ลายเซ็น ผอ./ผจก." class="bg-white rounded mx-auto h-16 max-w-full object-contain" />
            <p>({{ ticket.completion_approval.approver_name }})</p>
            <p class="mt-1 font-semibold">{{ s }}</p>
            <p>{{ ticket.completion_approval.status === 'approved' ? 'รับรองผล' : 'ไม่รับรองผล' }} · {{ fmtDateTime(ticket.completion_approval.signed_at) }}</p>
          </template>
          <template v-else-if="(s === 'เจ้าหน้าที่เทคโนโลยีสารสนเทศ' || s === 'เจ้าหน้าที่ฝ่ายเทคโนโลยีสารสนเทศ') && ticket.it_signature">
            <SignatureImage :src="ticket.it_signature.signature_data" alt="ลายเซ็นเจ้าหน้าที่ IT" class="bg-white rounded mx-auto h-16 max-w-full object-contain" />
            <p>({{ ticket.it_signature.signer_name }})</p>
            <p class="mt-1 font-semibold">{{ s }}</p>
            <p>ลงนาม · {{ fmtDateTime(ticket.it_signature.signed_at) }}</p>
          </template>
          <template v-else>
          <p class="flex h-16 items-end justify-center">.......................................................</p>
          <p v-if="s === 'ผอ./ผจก. ฝ่ายสนับสนุนและติดตั้ง' && ticket.completion_approval" class="mt-1">({{ ticket.completion_approval.approver_name }})</p>
          <p v-else-if="s === 'หัวหน้าฝ่าย / ผู้อนุมัติ' && (ticket.approval?.approver_name || ticket.details.approver_name)" class="mt-1">({{ ticket.approval?.approver_name || ticket.details.approver_name }})</p>
          <p v-else-if="(s === 'เจ้าหน้าที่เทคโนโลยีสารสนเทศ' || s === 'เจ้าหน้าที่ฝ่ายเทคโนโลยีสารสนเทศ') && ticket.assigned_name" class="mt-1">({{ ticket.assigned_name }})</p>
          <p v-else class="mt-1">( ....................................... )</p>
          <p class="mt-1 font-semibold">{{ s }}</p>
          <p class="mt-1">วันที่ ......../......../........</p>
          </template>
        </div>
      </div>
      <p v-if="ticket.approval?.decision_note" class="mt-5 whitespace-pre-wrap text-xs">หมายเหตุผู้อนุมัติ: {{ ticket.approval.decision_note }}</p>
      <p v-if="ticket.completion_approval_current && ticket.completion_approval?.decision_note" class="mt-3 whitespace-pre-wrap text-xs">หมายเหตุ ผอ./ผจก.: {{ ticket.completion_approval.decision_note }}</p>
      <p class="mt-10 text-right text-xs">{{ meta?.ticket_types[ticket.type].form }} · พิมพ์จากระบบ IT Hub</p>
    </article>
  </template>
</template>
