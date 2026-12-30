<script setup lang="ts">
import { computed, ref } from 'vue'
import { api, ApiError, type Ticket } from '@/api'
import { toast } from '@/store'
import { DEFAULT_COMPANY_NAME, companies, companiesFailed, loadCompanies, ticketCompany } from '@/companies'
import Modal from './Modal.vue'
import Icon from './Icon.vue'

/** Admin แก้บริษัทของผู้แจ้ง → หัวเอกสาร/โลโก้ตอนพิมพ์เปลี่ยนตาม ลายเซ็นเดิมไม่เปลี่ยน */
const props = defineProps<{ ticket: Ticket; busy: boolean }>()
const emit = defineEmits<{ updated: [ticket: Ticket, preserveDraft: boolean]; busy: [busy: boolean] }>()
const open = ref(false), saving = ref(false), error = ref(''), errors = ref<Record<string, string>>({})
const companyId = ref<number | ''>(''), reason = ref('')
const current = computed(() => ticketCompany(props.ticket.details))
const unchanged = computed(() => companyId.value === (current.value?.id ?? ''))

function start() {
  companyId.value = current.value?.id ?? ''
  reason.value = ''; error.value = ''; errors.value = {}; open.value = true
  loadCompanies().catch(() => {})
}
async function submit() {
  if (saving.value || props.busy || !companyId.value || unchanged.value) return
  const id = props.ticket.id
  saving.value = true; emit('busy', true); error.value = ''; errors.value = {}
  try {
    const t = await api.post<Ticket>(`/admin/tickets/${id}/company`, { company_id: companyId.value, from_company_id: current.value?.id ?? null, reason: reason.value })
    if (props.ticket.id !== id) return
    emit('updated', t, true); open.value = false
    toast(`เปลี่ยนบริษัทเป็น ${ticketCompany(t.details)?.name ?? ''} แล้ว · หัวเอกสารเปลี่ยนตาม`)
  } catch (e) { error.value = (e as Error).message; if (e instanceof ApiError) errors.value = e.errors }
  finally { saving.value = false; emit('busy', false) }
}
</script>

<template>
  <button type="button" class="ml-1 inline-flex items-center gap-1 text-xs text-brand-700 hover:underline disabled:opacity-50 dark:text-brand-300" :disabled="busy" @click="start">
    <Icon name="edit" :size="12" />{{ current ? 'แก้ไขบริษัท' : 'ระบุบริษัท' }}
  </button>
  <Modal v-if="open" title="แก้ไขบริษัทของผู้แจ้ง" @close="!saving && (open = false)">
    <form class="space-y-4 text-sm" @submit.prevent="submit">
      <p class="text-slate-600 dark:text-slate-300">บริษัทนี้ใช้เป็นชื่อและโลโก้หัวเอกสารตอนพิมพ์ ปัจจุบัน: <span class="font-medium">{{ current?.name ?? `${DEFAULT_COMPANY_NAME} (ค่าเริ่มต้น ไม่ได้เลือกไว้)` }}</span></p>
      <div>
        <label class="label" for="ticket-company">บริษัท *</label>
        <select id="ticket-company" v-model="companyId" class="input" :disabled="!companies" :aria-invalid="!!errors.company_id">
          <option value="" disabled>{{ companies ? 'เลือกบริษัท' : companiesFailed ? 'โหลดรายชื่อบริษัทไม่สำเร็จ' : 'กำลังโหลด…' }}</option>
          <option v-for="c in companies ?? []" :key="c.id" :value="c.id">{{ c.name }} ({{ c.code }})</option>
        </select>
        <p v-if="errors.company_id" class="mt-1 text-xs text-red-600 dark:text-red-400">{{ errors.company_id }}</p>
        <p v-if="companiesFailed" class="mt-1 text-xs text-red-600 dark:text-red-400">โหลดรายชื่อบริษัทไม่สำเร็จ <button type="button" class="underline" @click="loadCompanies().catch(() => {})">ลองใหม่</button></p>
      </div>
      <div>
        <label class="label" for="ticket-company-reason">เหตุผล (ไม่บังคับ)</label>
        <textarea id="ticket-company-reason" v-model="reason" class="input" rows="2" maxlength="2000" placeholder="เช่น ผู้แจ้งเลือกบริษัทผิด" />
      </div>
      <p class="rounded-lg bg-slate-50 p-3 text-xs text-slate-600 dark:bg-slate-900 dark:text-slate-300">ลายเซ็นที่ลงไว้แล้วไม่เปลี่ยน บันทึกการเปลี่ยนไว้ในไทม์ไลน์ (ภายใน) ถ้าใบงานปิดแล้วจะส่ง PDF ฉบับใหม่ไป NAS ส่วนใบเบิก–ยืมที่อนุมัติแล้วจะเปลี่ยนบริษัทในบันทึก FM-IT-008 ด้วย</p>
      <p v-if="error" class="text-sm text-red-600 dark:text-red-400">{{ error }}</p>
      <div class="flex justify-end gap-2">
        <button type="button" class="btn-secondary" :disabled="saving" @click="open = false">ยกเลิก</button>
        <button type="submit" class="btn-primary" :disabled="saving || busy || !companyId || unchanged">{{ saving ? 'กำลังบันทึก…' : 'บันทึก' }}</button>
      </div>
    </form>
  </Modal>
</template>
