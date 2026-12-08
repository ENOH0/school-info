import { Component, effect, inject, signal, untracked } from '@angular/core';
import { AdminApi } from '../../core/admin-api.service';
import { AdminState } from '../../core/admin-state.service';
import { AuditLog } from '../../core/admin.model';
import { apiError } from '../../core/api-error';

@Component({
  selector: 'app-audit-log-page',
  template: `
    <div class="head">
      <div><h1 class="page-title">ประวัติการแก้ไขข้อมูล</h1><p class="muted">แสดงบัญชีที่แก้ หัวข้อ ปี เวลา และค่าก่อน–หลัง (ล่าสุดไม่เกิน 500 รายการ)</p></div>
      <div class="filters">
        <label class="field">ปีการศึกษา
          <select class="select" (change)="state.termId.set(+$any($event.target).value)">
            @for(t of state.dataTerms();track t.id){<option [value]="t.id" [selected]="t.id===state.termId()">{{t.academicYear}}</option>}
          </select>
        </label>
        <label class="field">ฝ่าย
          <select class="select" (change)="departmentId.set(+$any($event.target).value)">
            <option value="0">ทุกฝ่าย</option>
            @for(d of state.departments();track d.id){<option [value]="d.id">{{d.name}}</option>}
          </select>
        </label>
      </div>
    </div>
    @if(error()){<p class="alert err">{{error()}}</p>}
    @else if(loading()){<p class="muted">กำลังโหลด…</p>}
    @else if(!rows().length){<div class="card empty">ยังไม่มีประวัติการแก้ไขในปีและฝ่ายที่เลือก</div>}
    @else{
      <div class="list">
        @for(row of rows();track row.id){
          <article class="card item">
            <div class="top"><div><span class="badge" [class.del]="row.action==='delete'" [class.restore]="row.action==='restore'">{{actionLabel(row.action)}}</span><strong>{{row.itemLabel}}</strong></div><time>{{row.createdAt}}</time></div>
            <div class="meta">{{row.departmentName || 'ไม่ระบุฝ่าย'}} · {{row.academicYear ? 'ปีการศึกษา '+row.academicYear : 'ไม่ระบุปี'}} · โดย <strong>{{row.userName}}</strong></div>
            @if(row.action==='update'){
              <div class="compare">
                <details class="before"><summary>ค่าก่อนแก้ไข</summary><pre>@for(line of diffLines(row.before,row.after,row);track $index){<span [class.changed]="line.changed">{{line.text || ' '}}</span>}</pre></details>
                <details class="after"><summary>ค่าหลังแก้ไข</summary><pre>@for(line of diffLines(row.after,row.before,row);track $index){<span [class.changed]="line.changed">{{line.text || ' '}}</span>}</pre></details>
              </div>
            } @else {
              <details><summary>{{row.action==='delete'?'ข้อมูลก่อนลบ':'รายละเอียดรายการ'}}</summary><pre>{{pretty(row.after ?? row.before,row)}}</pre></details>
            }
          </article>
        }
      </div>
    }
  `,
  styles: `
    .head,.filters,.top{display:flex;justify-content:space-between;align-items:flex-end;gap:12px;flex-wrap:wrap}.head{margin-bottom:20px}.head p{margin:0}.list{display:grid;gap:12px}.item{padding:16px}.top{align-items:center}.top>div{display:flex;align-items:center;gap:9px}.meta{color:var(--ink-2);font-size:14px;margin:8px 0}.badge{background:#dbeafe;color:#1e40af}.badge.del{background:#fee2e2;color:#991b1b}.badge.restore{background:#dcfce7;color:#166534}.compare{display:grid;grid-template-columns:1fr 1fr;gap:10px}summary{cursor:pointer;color:var(--blue-700);font-weight:600}pre{white-space:pre-wrap;word-break:break-word;background:var(--blue-50);border:1px solid var(--line);border-radius:7px;padding:10px;max-height:280px;overflow:auto;font-family:inherit;font-size:13px}pre span{display:block;min-height:1.35em;padding:1px 5px;border-radius:4px}.before .changed{background:#fee2e2;color:#991b1b;border-left:3px solid #ef4444}.after .changed{background:#dcfce7;color:#166534;border-left:3px solid #22c55e}.empty{padding:24px;text-align:center}@media(max-width:700px){.compare{grid-template-columns:1fr}.filters{width:100%}.filters .field{flex:1;min-width:140px}}
  `,
})
export class AuditLogPage {
  state=inject(AdminState); private api=inject(AdminApi);
  departmentId=signal(0); rows=signal<AuditLog[]>([]); loading=signal(true); error=signal('');
  constructor(){effect(()=>{const t=this.state.term();const d=this.departmentId();if(t)untracked(()=>this.load(t.academicYear,d));});}
  private load(year:number,dept:number){this.loading.set(true);this.error.set('');this.api.auditLogs(year,dept).subscribe({next:r=>{this.rows.set(r);this.loading.set(false);},error:e=>{this.error.set(apiError(e));this.loading.set(false);}});}
  actionLabel(a:AuditLog['action']){return({create:'เพิ่ม',update:'แก้ไข',delete:'ลบ',restore:'กู้คืน'})[a];}
  pretty(value:unknown,row:AuditLog){
    if(value===null||value===undefined)return '—';
    if(typeof value!=='object')return String(value);
    const v=value as Record<string,unknown>;
    const images=Array.isArray(v['images'])&&v['images'].length?`\nรูปประกอบ: ${v['images'].length} รูป${v['images'].map((x)=>`\n  • ${typeof x==='string'?x:'รูปประกอบ'}`).join('')}`:'';
    const tables=Array.isArray(v['tables']) ? v['tables'] as {caption: string; columns: string[]; rows: unknown[][]}[] : [];
    const extra=tables.map((table,i)=>`\n\nตารางที่ ${i+1} ${table.caption}\n${table.columns.join(' / ')}\n${table.rows.map(cells=>cells.map(cell=>this.valueText(cell)).join(' / ')).join('\n')}`).join('');
    if(v['_type']==='text'||(v['_type']!=='table'&&Object.prototype.hasOwnProperty.call(v,'text')))return `ข้อความ:\n${String(v['text']??'—')}${extra}${images}`;
    if(v['_type']==='table'||Array.isArray(v['rows'])){
      const rows=Array.isArray(v['rows'])?v['rows'] as Record<string,unknown>[]:[];
      const body=rows.length?rows.map((item,i)=>`แถวที่ ${i+1}\n${Object.entries(item).map(([key,val])=>`  ${row.columnLabels[key]||this.columnName(key)}: ${this.valueText(val)}`).join('\n')}`).join('\n\n'):'ยังไม่มีแถวข้อมูล';
      return `${v['text']?`ข้อความ:\n${String(v['text'])}\n\n`:''}${body}${extra}${v['copiedFrom']?`\n\nคัดลอกจาก: ${v['copiedFrom']}`:''}${images}`;
    }
    if(v['_type']==='topic'){
      const cols=Array.isArray(v['columns'])?v['columns'] as Record<string,unknown>[]:[];
      return [`ชื่อหัวข้อ: ${v['title']??'—'}`,`หมวด: ${v['chapter']??'—'}`,`รูปแบบข้อมูล: ${v['kind']??'—'}`,`กราฟ: ${this.chartName(v['chart'])}`,cols.length?`คอลัมน์:\n${cols.map((c,i)=>`  ${i+1}. ${c['name']} (${this.typeName(c['type'])})`).join('\n')}`:'คอลัมน์: ไม่มี (ความเรียง)'].join('\n');
    }
    const labels:Record<string,string>={description:'คำอธิบาย',senderName:'ชื่อผู้ส่งเอกสาร',fileSize:'ขนาดไฟล์',deletedAt:'วันที่ลบ',copiedFrom:'คัดลอกจาก'};
    return Object.entries(v).map(([key,val])=>`${labels[key]||row.columnLabels[key]||this.columnName(key)}: ${this.valueText(val)}`).join('\n');
  }
  diffLines(value:unknown,other:unknown,row:AuditLog){
    const lines=this.pretty(value,row).split('\n');
    const otherLines=new Set(this.pretty(other,row).split('\n'));
    return lines.map((text)=>({text,changed:!otherLines.has(text)}));
  }
  private columnName(key:string){const m=/^c(\d+)$/.exec(key);return m?`คอลัมน์ที่ ${m[1]}`:key;}
  private valueText(value:unknown){return value===null||value===''?'—':typeof value==='object'?JSON.stringify(value):String(value);}
  private typeName(value:unknown){return({text:'ข้อความ',number:'ตัวเลข',sum:'ผลรวม'})[String(value)]??String(value);}
  private chartName(value:unknown){return({bar:'กราฟแท่ง',line:'กราฟเส้น',pie:'กราฟวงกลม','ไม่แสดงกราฟ':'ไม่แสดงกราฟ'})[String(value)]??String(value??'ไม่แสดงกราฟ');}
}
