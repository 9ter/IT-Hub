// FM-IT-006 แผนงานบำรุงรักษาเครื่องคอมพิวเตอร์ และการสำรองข้อมูล — yearly plan with a month-end check.
// P / A are bitmasks per task and month: week1 = 1, week2 = 2, week3 = 4, week4 = 8.
export interface MaintTask {
  id: number; sort_order: number; section: string; task: string; frequency: string | null; responsible: string | null
  plan: Record<number, number>; actual: Record<number, number>
}
export interface MaintReview {
  checked_on: string | null; checker: string | null; notes: string | null; source: 'system' | 'import'
  updated_at: string; updated_by_name: string | null
}
export interface MaintDue { year: number; month: number; due_on: string; month_end: string; overdue: boolean }
export interface MaintHeader {
  team: string; update_note: string | null; notes: string | null
  prepared_by: string | null; prepared_on: string | null; reviewed_by: string | null; reviewed_on: string | null
  approved_by: string | null; approved_on: string | null; source_note: string | null; updated_at: string; updated_by_name: string | null
}
export interface MaintYear {
  year: number; current_year: number; current_month: number; today: string
  years: { year: number; tasks: number }[]
  plan: MaintHeader | null; tasks: MaintTask[]; reviews: Partial<Record<number, MaintReview>>; names: string[]
  due: MaintDue[]; form: { code: string; title: string; rev: string }
}
export interface MaintMonthTask { id: number; section: string; task: string; frequency: string | null; responsible: string | null; plan: number; actual: number }
export interface MaintMonth {
  year: number; month: number; today: string; started: boolean; weeks: { from: string; to: string }[]
  tasks: MaintMonthTask[]; review: MaintReview | null; names: string[]
  hints: { backups: number[]; repairs: number[]; pm: number[] }
  form: { code: string; title: string; rev: string }
}

export const MAINT_FORM_CODE = 'FM-IT-006'
export const maintMonths = ['ม.ค.', 'ก.พ.', 'มี.ค.', 'เม.ย.', 'พ.ค.', 'มิ.ย.', 'ก.ค.', 'ส.ค.', 'ก.ย.', 'ต.ค.', 'พ.ย.', 'ธ.ค.']
export const maintMonthNames = ['มกราคม', 'กุมภาพันธ์', 'มีนาคม', 'เมษายน', 'พฤษภาคม', 'มิถุนายน', 'กรกฎาคม', 'สิงหาคม', 'กันยายน', 'ตุลาคม', 'พฤศจิกายน', 'ธันวาคม']
export const weekBits = [1, 2, 4, 8]
export const hasWeek = (mask: number | undefined, w: number) => ((mask ?? 0) & weekBits[w]) !== 0
export const toggleWeek = (mask: number, w: number) => mask ^ weekBits[w]
export const weekCount = (mask: number) => weekBits.filter(b => mask & b).length

/** Weeks the frequency asks for, within the planned weeks: weekly / on demand = every planned week, n ครั้ง/เดือน = spread. */
export function suggestedWeeks(frequency: string | null, plan: number): number {
  const m = (frequency ?? '').match(/(\d+)\s*ครั้ง\s*\/\s*(เดือน|สัปดาห์)/)
  if (!m || m[2] === 'สัปดาห์') return plan
  const n = Number(m[1])
  const pick = n <= 1 ? [0] : n === 2 ? [0, 2] : n === 3 ? [0, 1, 2] : [0, 1, 2, 3]
  return pick.reduce((mask, w) => mask | weekBits[w], 0) & plan
}

/** Groups consecutive tasks of the same section (order as saved). */
export function maintSections<T extends { section: string }>(tasks: T[]): { title: string; tasks: T[] }[] {
  const out: { title: string; tasks: T[] }[] = []
  for (const t of tasks) {
    const last = out[out.length - 1]
    if (last && last.title === t.section) last.tasks.push(t)
    else out.push({ title: t.section, tasks: [t] })
  }
  return out
}

/** Per admin and month: the popup was put off until tomorrow. */
const SNOOZE_KEY = 'ithub.maint.snooze'
export function snoozed(adminId: number, due: MaintDue, today: string): boolean {
  try { return localStorage.getItem(`${SNOOZE_KEY}.${adminId}.${due.year}-${due.month}`) === today } catch { return false }
}
export function snooze(adminId: number, due: MaintDue, today: string) {
  try { localStorage.setItem(`${SNOOZE_KEY}.${adminId}.${due.year}-${due.month}`, today) } catch { /* private mode */ }
}
