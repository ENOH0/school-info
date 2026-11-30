import { Component, computed, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { AdminApi } from '../../core/admin-api.service';
import { AdminState } from '../../core/admin-state.service';
import { periodLabel } from '../../core/admin.model';
import { apiError } from '../../core/api-error';

// จัดการปีการศึกษา (เฉพาะผู้ดูแลระบบ)
@Component({
  selector: 'app-terms-page',
  imports: [FormsModule],
  template: `
    <h1 class="page-title">เล่มปีการศึกษา</h1>
    <p class="muted">เพิ่มเล่มปีการศึกษาใหม่ก่อนเปิดให้ฝ่ายต่าง ๆ กรอกข้อมูล ปี "ปัจจุบัน" จะถูกเลือกไว้ให้อัตโนมัติ</p>
    <p class="muted">
      <strong>เผยแพร่</strong> = เล่มขึ้นหน้าสาธารณะให้คนนอกเห็น และ<strong>ล็อก</strong> ฝ่ายต่าง ๆ แก้ข้อมูลของปีนั้นไม่ได้
      ถ้าต้องแก้ ให้กด "ยกเลิกเผยแพร่" ก่อน
    </p>

    <form class="card add row-gap" (ngSubmit)="add()">
      <label class="field">ปีการศึกษา
        <input class="input" type="number" name="year" [(ngModel)]="year" min="2500" max="2700" />
      </label>
      <button class="btn primary" type="submit" [disabled]="busy()">+ เพิ่มเล่มปีการศึกษา</button>
    </form>

    @if (message()) {
      <p class="alert" [class.err]="isError()">{{ message() }}</p>
    }

    <ul class="list">
      @for (t of terms(); track t.id) {
        <li class="item">
          <span class="name">
            {{ label(t.academicYear, 0) }}
            @if (t.isPublished) {
              <span class="pub">● เผยแพร่แล้ว</span>
              <small class="muted">{{ t.publishedAt }}</small>
            } @else {
              <span class="draft">○ ยังไม่เผยแพร่</span>
            }
          </span>
          <span class="acts">
            @if (t.isCurrent) {
              <span class="badge">ปีปัจจุบัน</span>
            } @else {
              <button class="btn ghost sm" (click)="setCurrent(t.id)" [disabled]="busy()">ตั้งเป็นปัจจุบัน</button>
            }
            @if (t.isPublished) {
              @if (confirmId() === t.id) {
                <button class="btn danger sm" (click)="publish(t.id, false)" [disabled]="busy()">ยืนยันยกเลิกเผยแพร่</button>
                <button class="btn ghost sm" (click)="confirmId.set(0)">ไม่ยกเลิก</button>
              } @else {
                <button class="btn ghost sm" (click)="confirmId.set(t.id)" [disabled]="busy()">ยกเลิกเผยแพร่</button>
              }
            } @else {
              @if (confirmId() === t.id) {
                <button class="btn primary sm" (click)="publish(t.id, true)" [disabled]="busy()">ยืนยันเผยแพร่และล็อก</button>
                <button class="btn ghost sm" (click)="confirmId.set(0)">ไม่ใช่ตอนนี้</button>
              } @else {
                <button class="btn primary sm" (click)="confirmId.set(t.id)" [disabled]="busy()">เผยแพร่</button>
              }
            }
            @if (!t.isPublished && !t.isCurrent) {
              @if (deleteId() === t.id) {
                <span class="delete-confirm">
                  <label>พิมพ์ {{ t.academicYear }} เพื่อยืนยัน
                    <input class="input" type="number" [(ngModel)]="deleteYear" [ngModelOptions]="{standalone:true}" />
                  </label>
                  <button class="btn danger sm" (click)="remove(t.id,t.academicYear)" [disabled]="busy() || deleteYear !== t.academicYear">ยืนยันลบเล่มว่าง</button>
                  <button class="btn ghost sm" (click)="cancelDelete()">ยกเลิก</button>
                </span>
              } @else {
                <button class="btn danger sm" (click)="startDelete(t.id)" [disabled]="busy()">ลบเล่ม</button>
              }
            }
          </span>
        </li>
      } @empty {
        <li class="item muted">ยังไม่มีปีการศึกษา</li>
      }
    </ul>
  `,
  styles: `
    .add { margin: 16px 0; max-width: 560px; }
    .add .input { width: 140px; }
    .list { list-style: none; padding: 0; margin: 16px 0 0; max-width: 760px; }
    .item { display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; padding: 10px 14px; border-bottom: 1px solid var(--line); }
    .name { display: flex; gap: 8px; align-items: baseline; flex-wrap: wrap; }
    .acts { display: flex; gap: 6px; align-items: center; flex-wrap: wrap; }
    .delete-confirm { display:flex;align-items:flex-end;gap:6px;flex-wrap:wrap;padding:7px;border:1px solid #fecaca;background:#fff7f7;border-radius:7px; }
    .delete-confirm label { font-size:12px;color:#991b1b;display:flex;flex-direction:column;gap:2px; }
    .delete-confirm .input { width:110px;padding:5px 8px; }
    .pub { font-size: 13px; font-weight: 600; color: #047857; }
    .draft { font-size: 13px; color: var(--ink-2); }
    p.alert { max-width: 560px; }
  `,
})
export class TermsPage {
  state = inject(AdminState);
  private api = inject(AdminApi);

  terms = computed(() => this.state.dataTerms());
  label = periodLabel;
  busy = signal(false);
  message = signal('');
  isError = signal(false);

  year = new Date().getFullYear() + 543;
  add() {
    this.run(this.api.addTerm(Number(this.year)), `เล่มเพิ่มปีการศึกษา ${this.year} แล้ว`);
  }

  confirmId = signal(0);
  deleteId = signal(0);
  deleteYear: number | null = null;

  publish(id: number, on: boolean) {
    this.confirmId.set(0);
    this.run(this.api.publishTerm(id, on), on ? 'เผยแพร่แล้ว เล่มขึ้นหน้าสาธารณะและล็อกการแก้ไข' : 'ยกเลิกเผยแพร่แล้ว ฝ่ายต่าง ๆ แก้ไขได้อีกครั้ง');
  }

  setCurrent(id: number) {
    this.run(this.api.setCurrentTerm(id), 'ตั้งปีการศึกษาปัจจุบันแล้ว');
  }

  startDelete(id:number){this.confirmId.set(0);this.deleteId.set(id);this.deleteYear=null;this.message.set('');}
  cancelDelete(){this.deleteId.set(0);this.deleteYear=null;}
  remove(id:number,year:number){
    if(this.deleteYear !== year)return;
    this.deleteId.set(0);
    this.run(this.api.deleteTerm(id,year),`ลบเล่มว่างปีการศึกษา ${year} แล้ว`);
  }

  private run(req: ReturnType<AdminApi['addTerm']>, okText: string) {
    this.busy.set(true);
    this.message.set('');
    req.subscribe({
      next: async () => {
        await this.state.reload();
        this.busy.set(false);
        this.message.set(okText);
        this.isError.set(false);
      },
      error: (e) => {
        this.busy.set(false);
        this.message.set(apiError(e));
        this.isError.set(true);
      },
    });
  }
}
