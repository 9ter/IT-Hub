<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import { fmtFormDate } from '@/format'
import { hasWeek, maintMonths, maintSections, type MaintTask, type MaintYear } from '@/maintenance'
import atsLogo from '@/assets/ats-logo.png'
import '@fontsource/noto-serif-thai/400.css'
import '@fontsource/noto-serif-thai/700.css'

/** FM-IT-006 printed like the original sheet: P / A rows per task over 12 months × 4 weeks. */
const props = defineProps<{ data: MaintYear }>()
const root = ref<HTMLElement | null>(null)
const sections = computed(() => maintSections(props.data.tasks))
/** Line 1 sits on the P row, line 2 on the A row — the first task of a section shows the section title first, as on paper. */
function lines(t: MaintTask, first: boolean): [string, string] {
  if (first) return ['', t.task.replace(/\n/g, ' ')]
  const [a, ...rest] = t.task.split('\n')
  return [a, rest.join(' ')]
}
/** Cross-hatch of the A cells as a few vector lines (CSS gradients / tiled images make Chrome's print preview hang). */
const HATCH = [-6, 0, 6, 12].map(x => `M${x} 0L${x + 6} 10M${x + 6} 0L${x} 10`).join('')
const weeks = Array.from({ length: 48 }, (_, i) => ({ month: Math.floor(i / 4) + 1, week: i % 4 }))
const signers = computed(() => {
  const p = props.data.plan
  return [
    { label: 'ผู้จัดทำ', name: p?.prepared_by, date: p?.prepared_on },
    { label: 'ผู้ทบทวน', name: p?.reviewed_by, date: p?.reviewed_on },
    { label: 'ผู้อนุมัติ', name: p?.approved_by, date: p?.approved_on },
  ]
})
async function prepare() {
  await Promise.all([document.fonts.load('7pt "Noto Serif Thai"', 'แผนงานบำรุงรักษา ABC 0123'), document.fonts.load('700 14pt "Noto Serif Thai"', 'แผนงานบำรุงรักษา')])
  await nextTick()
  await Promise.all(Array.from(root.value?.querySelectorAll('img') || []).map(img => img.decode().catch(() => {})))
}
defineExpose({ prepare })
</script>

<template>
  <div ref="root" class="maint-print">
    <article class="sheet">
      <header>
        <img :src="atsLogo" alt="Atthasan" />
        <h1>{{ data.form.title }}</h1>
      </header>
      <div class="subhead"><b>ทีมดำเนินงาน : {{ data.plan?.team }}</b><b>{{ data.plan?.update_note || '' }}</b></div>
      <table class="plan-table">
        <colgroup><col style="width:6mm" /><col style="width:94mm" /><col v-for="w in weeks" :key="`${w.month}-${w.week}`" /><col style="width:19mm" /><col style="width:18mm" /></colgroup>
        <thead>
          <tr><th rowspan="3">No.</th><th rowspan="3">หัวข้อการดำเนินงาน</th><th colspan="48">ปี {{ data.year }}</th><th rowspan="3">ความถี่</th><th rowspan="3">ผู้รับผิดชอบ</th></tr>
          <tr><th v-for="m in maintMonths" :key="m" colspan="4" class="month">{{ m }}</th></tr>
          <tr><th v-for="w in weeks" :key="`${w.month}-${w.week}`" :class="['wk', { ms: w.week === 0 }]">{{ w.week + 1 }}</th></tr>
        </thead>
        <tbody v-for="(s, si) in sections" :key="si">
          <tr v-if="si > 0" class="spacer"><td :colspan="52" /></tr>
          <template v-for="(t, ti) in s.tasks" :key="t.id">
            <tr class="p">
              <td class="no">{{ ti === 0 ? si + 1 : '' }}</td>
              <td class="task"><span v-if="ti === 0" class="section">{{ s.title }}</span><template v-else>{{ lines(t, false)[0] }}</template></td>
              <td v-for="w in weeks" :key="`${w.month}-${w.week}`" :class="['c', { ms: w.week === 0, plan: hasWeek(t.plan[w.month], w.week) }]" />
              <td rowspan="2" class="center">{{ t.frequency || '' }}</td>
              <td rowspan="2" class="center">{{ t.responsible || '' }}</td>
            </tr>
            <tr class="a">
              <td class="no" />
              <td class="task">{{ lines(t, ti === 0)[1] }}</td>
              <td v-for="w in weeks" :key="`${w.month}-${w.week}`" :class="['c', { ms: w.week === 0, done: hasWeek(t.actual[w.month], w.week) }]"><template v-if="hasWeek(t.actual[w.month], w.week)"><svg class="hatch" viewBox="0 0 12 10" preserveAspectRatio="none" aria-hidden="true"><path :d="HATCH" /></svg></template></td>
            </tr>
          </template>
        </tbody>
      </table>
      <p class="legend"><span class="box plan" /> P : Plan(แผนการทำ) <span class="box done"><svg class="hatch" viewBox="0 0 12 10" preserveAspectRatio="none" aria-hidden="true"><path :d="HATCH" /></svg></span> A : Actual(ทำจริง) <span class="weeks">สัปดาห์ที่ 1 วันที่ 1-7, สัปดาห์ที่ 2 วันที่ 8-14, สัปดาห์ที่ 3 วันที่ 15-21, สัปดาห์ที่ 4 วันที่ 22-31</span></p>
      <section class="bottom">
        <div class="notes"><b>หมายเหตุ :</b><p>{{ data.plan?.notes || '' }}</p><i /><i /></div>
        <table class="sign">
          <tr><th v-for="s in signers" :key="s.label">{{ s.label }}</th></tr>
          <tr class="name"><td v-for="s in signers" :key="s.label">{{ s.name || '' }}</td></tr>
          <tr><td v-for="s in signers" :key="s.label" class="date">วันที่ {{ fmtFormDate(s.date) }}</td></tr>
        </table>
      </section>
      <footer>{{ data.form.code }}, {{ data.form.rev }}</footer>
    </article>
  </div>
</template>

<style scoped>
.maint-print{display:none;color:#000;font-family:'Noto Serif Thai',serif;font-size:7.5pt;line-height:1.3}
.sheet{width:277mm;background:#fff}
header{position:relative;display:flex;align-items:center;justify-content:center;min-height:14mm}
header img{position:absolute;left:0;top:0;width:24mm;height:14mm;object-fit:contain;object-position:left center}
header h1{font-size:15pt;font-weight:700;margin:0}
.subhead{display:flex;justify-content:space-between;margin:1mm 0 1mm;font-size:8.5pt}
.plan-table{width:100%;border-collapse:collapse;table-layout:fixed}
.plan-table th,.plan-table td{border:.2mm solid #000;padding:0 .8mm;vertical-align:middle}
.plan-table thead th{background:#c0c0c0;font-weight:700;text-align:center;font-size:7.5pt;padding:.3mm .2mm}
.plan-table thead th.wk{font-size:6pt;font-weight:400;padding:0}
.plan-table tbody tr{height:5.3mm;break-inside:avoid}
.plan-table tbody tr.p td.c,.plan-table tbody tr.a td.c{padding:0;border-left:.1mm dotted #777;border-right:.1mm dotted #777}
.plan-table td.c.ms,.plan-table th.ms{border-left:.25mm solid #000 !important}
.plan-table tbody tr.p td{border-bottom:none}.plan-table tbody tr.a td{border-top:none}
.plan-table tbody tr.p td.c{border-bottom:.1mm dotted #999}
.plan-table td.plan{background:#333399}
.plan-table td.done{background:#ffff00}
.hatch{display:block;width:100%;height:100%;min-height:4.8mm}.hatch path{stroke:#000;stroke-width:.12mm;vector-effect:non-scaling-stroke;fill:none}
.plan-table td.no{text-align:center;font-weight:700}
.plan-table td.task{white-space:nowrap;overflow:hidden;text-overflow:ellipsis;font-size:7.2pt}
.plan-table td.center{text-align:center;font-size:7pt}
.section{color:#e00000;font-weight:700;text-decoration:underline}
.plan-table tr.spacer td{height:2.5mm;border-left:none;border-right:none}
.legend{display:flex;align-items:center;gap:1.5mm;margin:1.2mm 0;font-size:7pt}
.legend .weeks{margin-left:8mm}
.box{display:inline-block;width:4mm;height:3mm;border:.2mm solid #000}
.box.plan{background:#333399}.box.done{background:#ffff00;overflow:hidden}.box .hatch{min-height:0}
.bottom{display:flex;gap:4mm;break-inside:avoid}
.notes{flex:1;border-top:.2mm solid #000;padding-top:.8mm}
.notes p{margin:.5mm 0 0;white-space:pre-line;min-height:4.8mm;border-bottom:.2mm solid #000}.notes i{display:block;height:4.8mm;border-bottom:.2mm solid #000}
.sign{width:118mm;border-collapse:collapse;table-layout:fixed}
.sign th,.sign td{border:.2mm solid #000;text-align:center;padding:.5mm 1mm}
.sign th{font-weight:700}
.sign tr.name td{height:12mm;vertical-align:bottom;border-bottom:none}
.sign td.date{text-align:left;border-top:none}
footer{margin-top:2mm;font-size:7pt}
@page maintLandscape{size:A4 landscape;margin:8mm 10mm 8mm}
@media print{
  .maint-print{display:block}
  .sheet{page:maintLandscape;print-color-adjust:exact;-webkit-print-color-adjust:exact}
}
</style>
