const BASE = `${import.meta.env.BASE_URL}api`

export class ApiError extends Error {
  constructor(
    message: string,
    public status: number,
    public errors: Record<string, string> = {},
  ) {
    super(message)
  }
}

type Query = Record<string, string | number | boolean | null | undefined>

async function request<T>(method: string, path: string, body?: unknown, query?: Query): Promise<T> {
  let url = BASE + path
  if (query) {
    const qs = new URLSearchParams()
    for (const [k, v] of Object.entries(query)) {
      if (v !== null && v !== undefined && v !== '') qs.set(k, String(v))
    }
    if ([...qs].length) url += '?' + qs
  }

  const headers: Record<string, string> = { Accept: 'application/json' }
  let payload: BodyInit | undefined
  if (body instanceof FormData) {
    payload = body
  } else if (body !== undefined) {
    headers['Content-Type'] = 'application/json'
    payload = JSON.stringify(body)
  }
  // server ต้องเห็น header นี้ในทุกคำขอที่ไม่ใช่ GET (กัน CSRF)
  if (method !== 'GET') headers['X-IT-Hub'] = '1'

  let res: Response
  try {
    res = await fetch(url, { method, headers, body: payload, credentials: 'same-origin' })
  } catch {
    throw new ApiError('เชื่อมต่อเซิร์ฟเวอร์ไม่ได้ กรุณาตรวจสอบอินเทอร์เน็ต', 0)
  }

  const data = await res.json().catch(() => null)
  if (!res.ok) {
    if (res.status === 401 && path !== '/auth/login') onUnauthorized?.()
    throw new ApiError(data?.message ?? `เกิดข้อผิดพลาด (${res.status})`, res.status, data?.errors ?? {})
  }
  return data as T
}

let onUnauthorized: (() => void) | null = null
export function setUnauthorizedHandler(fn: () => void) {
  onUnauthorized = fn
}

export const api = {
  get: <T>(path: string, query?: Query) => request<T>('GET', path, undefined, query),
  post: <T>(path: string, body?: unknown) => request<T>('POST', path, body ?? {}),
  put: <T>(path: string, body: unknown) => request<T>('PUT', path, body),
  patch: <T>(path: string, body: unknown) => request<T>('PATCH', path, body),
  del: <T>(path: string, body?: unknown) => request<T>('DELETE', path, body),
}

export const photoUrl = (ticketId: number) => `${BASE}/admin/tickets/${ticketId}/photo`

// ---------- Types ----------
export type TicketType = 'repair' | 'service' | 'email' | 'borrow' | 'purchase'
export interface BorrowItem {device_kind:'notebook'|'other';item:string;quantity:number}
export type TicketStatus = 'new' | 'accepted' | 'in_progress' | 'waiting' | 'done' | 'rejected' | 'cancelled'
export type Priority = 'low' | 'normal' | 'high' | 'urgent'
export type AssetStatus = 'active' | 'repair' | 'spare' | 'retired'

export interface Meta {
  app_url: string
  ticket_types: Record<TicketType, { label: string; form: string }>
  ticket_statuses: Record<TicketStatus, string>
  ticket_priorities: Record<Priority, string>
  asset_statuses: Record<AssetStatus, string>
  service_actions: Record<string, string>
  service_actions_retired?: string[]
  device_kinds: Record<string, string>
  email_companies: Record<string, string>
  purchase_items: Record<string, string>
  purchase_items_retired?: string[]
  categories: { id: number; name: string; icon: string }[]
}

export interface Admin {
  id: number
  username: string
  display_name: string
}

export interface AdminRow extends Admin {
  signature_data: string | null
  signature_updated_at: string | null
  is_active: number
  last_login_at: string | null
  created_at: string
}

export interface PublicAsset {
  asset_code: string
  category: string | null
  category_icon: string | null
  company: string
  brand_model: string | null
  holder_nickname: string | null
  department: string | null
  location: string | null
  status: AssetStatus
  open_tickets: { ticket_no: string; type: TicketType; status: TicketStatus; created_at: string }[]
  recent_maintenance: { kind: 'BM' | 'PM'; performed_on: string }[]
}

export interface TicketLog {
  id?: number
  from_status: TicketStatus | null
  to_status: TicketStatus | null
  note: string | null
  is_public?: number
  created_at: string
  admin_name: string | null
}

export interface EmailResult { created: boolean; assigned_email: string; images: string[] }

export interface PublicTicket {
  email_result?: EmailResult
  borrow_approval_status?: 'pending'|'approved'|'rejected'
  approval_status: 'pending' | 'approved' | 'rejected' | null
  ticket_no: string
  type: TicketType
  title: string
  status: TicketStatus
  priority: Priority
  resolution: string | null
  created_at: string
  started_at: string | null
  finished_at: string | null
  asset_code: string | null
  logs: TicketLog[]
}

export interface TicketRow {
  nas_archive_status?: string|null
  id: number
  ticket_no: string
  type: TicketType
  title: string
  status: TicketStatus
  priority: Priority
  requester_name: string
  requester_dept: string | null
  /** ชื่อบริษัทที่ผู้ขอเลือก (ใบก่อนมีการเลือกบริษัท = null) */
  requester_company?: string | null
  created_at: string
  finished_at?: string | null
  asset_code: string | null
  assigned_name: string | null
  deleted_at?: string | null
  delete_reason?: string | null
  deleted_by_name?: string | null
}

export interface ArchiveStatus {id:number;status:string;filename:string|null;relative_path?:string|null;attempts:number;sent_at:string|null;last_error:string|null;created_at:string}
/** ลายเซ็นที่ผู้อนุมัติลงนามแล้ว (อนุมัติ/ไม่อนุมัติ) ที่บัญชีนี้ยังไม่เห็น — ใช้ในกระดิ่งแจ้งเตือน */
export interface SignatureNotice {
  id: number
  ticket_id: number
  ticket_no: string
  type: TicketType
  title: string
  stage: string
  status: 'approved' | 'rejected'
  approver_name: string
  role: string
  signed_at: string
}

export interface Ticket extends TicketRow {
  email_result?: EmailResult
  request_edit_version?: string
  request_edit_return?: RequestEditReturn|null
  request_edit_history?: {id:number;admin_id:number|null;admin_name:string|null;edit_request_id:number|null;reason:string;before_snapshot:string;after_snapshot:string;created_at:string}[]
  nas_archive?: ArchiveStatus|null
  borrow_approval?: {status:'pending'|'approved'|'rejected';admin_id:number|null;admin_name:string|null;decision_note:string|null;decided_at:string|null;document_id:number|null;document_no:string|null;document_status:string|null}
  receipt_signature?: Pick<ItSignature,'admin_id'|'signer_name'|'signature_data'|'signed_at'> | null
  purchase_fields?: PurchaseFields
  purchase_approvals?: Partial<Record<PurchaseRole,(Approval & {current:boolean})|null>>
  purchase_signing_roles?: Record<PurchaseRole,{stage:string;label:string}>
  purchase_default_approver_ids?: Partial<Record<PurchaseRole,number|null>>
  print_form?: import('./documents').DocumentDefinition
  /** FM-IT-009 ผู้จัดการฝ่าย (optional, requested by IT) */
  email_manager_approval?: Approval | null
  it_signature: ItSignature | null
  completion_required: boolean
  completion_revision: number
  completion_approval: Approval | null
  completion_approval_current: boolean
  default_completion_approver_id: number | null
  /** FM-IT-010 only: ผู้ช่วยกรรมการผู้จัดการ signs the result together with ผอ./ผจก. before closing */
  completion_md_approval?: Approval | null
  completion_md_approval_current?: boolean
  default_completion_md_approver_id?: number | null
  requester_signature: RequesterSignature | null
  approval: Approval | null
  description: string | null
  details: Record<string, unknown>
  asset_id: number | null
  asset_model: string | null
  requester_phone: string | null
  requester_email: string | null
  location: string | null
  assigned_to: number | null
  resolution: string | null
  fix_method: 'internal' | 'outsource' | null
  outsource_vendor: string | null
  has_photo: boolean
  has_pdf?: boolean
  started_at: string | null
  updated_at: string
  logs: TicketLog[]
}

export interface Approver {
  id: number
  full_name: string
  company: string
  companies?: string[]
  department: string | null
  position: string | null
}

export interface RequesterSignature {
  requester_name: string
  signature_data: string
  signed_at: string
}

export interface ItSignature {
  admin_id: number
  signer_name: string
  signature_data: string
  signed_at: string
  work_revision: number
}

export interface Employee extends Approver {
  member_ids?: number[]
  source_user_id: number | null
  source_company_id: number | null
  email: string | null
  phone: string | null
  is_active: number
  can_approve: number
  synced_at: string | null
}

export interface Approval {
  stage: 'request' | 'completion' | 'purchase_director' | 'purchase_purchasing' | 'purchase_md' | 'completion_md' | 'email_manager'
  attempt: number
  work_revision: number | null
  resolution_snapshot: string | null
  employee_id: number
  approver_name: string
  approver_email: string
  approver_company: string
  approver_department: string | null
  status: 'pending' | 'approved' | 'rejected'
  mail_status: 'pending' | 'sent' | 'failed'
  mail_attempts: number
  mail_sent_at: string | null
  mail_error: string | null
  expires_at: string | null
  signed_at: string | null
  signature_data: string | null
  decision_note: string | null
}

export type PurchaseRole = 'director'|'purchasing'|'md'
export interface RequestEditReturn {
  id:number;reason:string;requester_email:string;status:'pending'|'submitted'|'superseded';expires_at:string;created_at:string;submitted_at:string|null;mail_status:'pending'|'sent'|'failed';mail_error:string|null
}
export interface PurchaseRequestData {
  description:string;position:string;urgent:boolean;need_by:string;items:string[];item_quantities:Record<string,number|''>;item_details:Record<string,string>;item_other:string;spec_cpu:string;spec_ram:string;spec_storage:string;spec_display:string;spec_other:string
}
export interface BorrowRequestData {
  description:string;borrow_items:{device_kind:'notebook'|'other'|'';item:string;quantity:number|''}[];start_date:string;end_date:string
}
export interface PurchaseFields {
  vendor:string|null;vendor_phone:string|null;quotation:string|null;quotation_date:string|null;amount:string|null;vat:string|null
}

export interface AssetRow {
  id: number
  asset_code: string
  company: string
  brand_model: string | null
  serial_no: string | null
  hostname: string | null
  /** Type column of the FM-IT-001 register, as written (e.g. "AIO/ATSACC03") */
  asset_type: string | null
  /** หมายเหตุ column of the FM-IT-001 register (separate from internal notes) */
  remark: string | null
  holder_name: string | null
  holder_nickname: string | null
  department: string | null
  location: string | null
  status: AssetStatus
  registered_at: string | null
  category_name: string | null
  open_tickets: number
}

export interface MaintenanceRecord {
  id: number
  kind: 'BM' | 'PM'
  performed_on: string
  detail: string
  duration: string | null
  performed_by: string | null
  ticket_id: number | null
  ticket_no: string | null
}

export interface Asset extends Omit<AssetRow, 'open_tickets'> {
  category_id: number | null
  warranty_until: string | null
  specs: string | null
  notes: string | null
  tickets: { id: number; ticket_no: string; type: TicketType; title: string; status: TicketStatus; created_at: string; finished_at: string | null }[]
  maintenance: MaintenanceRecord[]
}

export interface Paged<T> {
  data: T[]
  total: number
  page: number
  per_page: number
}

export interface Dashboard {
  by_status: Partial<Record<TicketStatus, number>>
  open_by_type: Partial<Record<TicketType, number>>
  open_total: number
  created_today: number
  created_month: number
  done_month: number
  avg_minutes_30d: number | null
  queue: TicketRow[]
  assets_by_category: Record<string, number>
}
