import { Component, ElementRef, afterRenderEffect, computed, effect, inject, input, signal, viewChild } from '@angular/core';
import { RouterLink } from '@angular/router';
import { Book, termLabel } from '../../core/book.model';
import { BookService } from '../../core/book.service';
import { SectionView, buildView } from '../../core/search';
import { Hl } from '../../shared/hl/hl';

import { Chart } from '../../shared/chart/chart';
import { SITE } from '../../site.config';
import { downloadBook, downloadTable } from '../../core/book-export';
import { TableBlock } from '../../core/book.model';
import { AuthService } from '../../core/auth.service';
@Component({
  selector: 'app-book',
  imports: [RouterLink, Hl, Chart],
  templateUrl: './book.html',
  styleUrl: './book.scss',
  // กด Ctrl+F ที่ไหนก็ได้ในหน้านี้ จะมาที่ช่องค้นหาของเรา
  host: { '(window:keydown)': 'onWindowKey($event)', '(window:beforeprint)': 'onBeforePrint()' },
})
export class BookPage {
  // id มาจาก URL /book/:id (เปิดใช้ด้วย withComponentInputBinding ใน app.config.ts)
  id = input.required<string>();

  private service = inject(BookService);
  private host = inject<ElementRef<HTMLElement>>(ElementRef);
  private searchBox = viewChild<ElementRef<HTMLInputElement>>('searchBox');
  auth = inject(AuthService);

  book = signal<Book | null>(null);
  error = signal(false);

  site = SITE;
  printedAt = signal('');
  query = signal(''); // คำค้น
  current = signal(0); // ตอนนี้อยู่ที่คำที่เจอลำดับไหน
  expandedSubgroups = signal<ReadonlySet<string>>(new Set());
  expandedChapters = signal<ReadonlySet<string>>(new Set());
  mobileTocOpen = signal(false);
  previewImage = signal<{ src: string; alt: string } | null>(null);

  // ข้อมูลพร้อมแสดงผล คำนวณใหม่อัตโนมัติเมื่อ book หรือ query เปลี่ยน
  view = computed(() => {
    const b = this.book();
    return b ? buildView(b, this.query()) : null;
  });
  total = computed(() => this.view()?.total ?? 0);
  hasQuery = computed(() => this.query().trim().length > 0);
  label = computed(() => {
    const b = this.book();
    return b ? termLabel(b.term) : '';
  });

  constructor() {
    // โหลดเล่มใหม่ทุกครั้งที่ id เปลี่ยน
    effect((onCleanup) => {
      const id = Number(this.id());
      this.book.set(null);
      this.error.set(false);
      this.query.set('');
      this.expandedSubgroups.set(new Set());
      this.expandedChapters.set(new Set());
      this.mobileTocOpen.set(false);
      const sub = this.service.getBook(id).subscribe({
        next: (b) => this.book.set(b),
        error: () => this.error.set(true),
      });
      onCleanup(() => sub.unsubscribe());
    });

    // หลังหน้าจอวาดเสร็จ เลื่อนไปที่คำที่เลือกอยู่
    afterRenderEffect(() => {
      const i = this.current();
      if (!this.hasQuery() || this.total() === 0) return;
      const el = this.host.nativeElement.querySelector(`mark[data-hit="${i}"]`);
      el?.scrollIntoView({ block: 'center', behavior: 'smooth' });
    });

    effect((onCleanup) => {
      if (!this.previewImage() || typeof document === 'undefined') return;
      const previous = document.body.style.overflow;
      document.body.style.overflow = 'hidden';
      onCleanup(() => (document.body.style.overflow = previous));
    });
  }

  onQuery(value: string) {
    this.query.set(value);
    this.current.set(0);
  }

  next() {
    const t = this.total();
    if (t) this.current.update((i) => (i + 1) % t);
  }

  prev() {
    const t = this.total();
    if (t) this.current.update((i) => (i - 1 + t) % t);
  }

  clear() {
    this.onQuery('');
    this.searchBox()?.nativeElement.focus();
  }

  openImage(src: string, alt: string) {
    this.previewImage.set({ src, alt });
  }

  closeImage() {
    this.previewImage.set(null);
  }

  // คลิกสารบัญ: ถ้ากำลังค้นหาและหัวข้อนี้มีคำที่เจอ ให้ไปที่คำแรกของหัวข้อ ไม่อย่างนั้นไปที่หัวข้อ
  goSection(s: SectionView) {
    const sections = this.view()?.sections ?? [];
    const mobile = typeof window !== 'undefined' && window.matchMedia('(max-width: 900px)').matches;
    const navigate = () => {
      if (this.hasQuery() && s.hits > 0) {
        let start = 0;
        for (const x of sections) {
          if (x.id === s.id) break;
          start += x.hits;
        }
        this.current.set(start);
        // กดหัวข้อเดิมซ้ำก็ยังต้องเลื่อนไปยังคำที่พบ แม้ค่า current จะไม่เปลี่ยน
        requestAnimationFrame(() => {
          this.host.nativeElement.querySelector(`mark[data-hit="${start}"]`)
            ?.scrollIntoView({ block: 'center', behavior: 'smooth' });
        });
      } else {
        this.scrollToSection(s.id, mobile);
      }
    };

    if (mobile) {
      // ต้องปิดสารบัญและรอ layout ใหม่ก่อนคำนวณตำแหน่ง มิฉะนั้นความสูงของแผงที่เปิดอยู่จะทำให้เลื่อนคลาด
      this.mobileTocOpen.set(false);
      requestAnimationFrame(() => requestAnimationFrame(navigate));
    } else {
      navigate();
    }
  }

  private scrollToSection(id: string, mobile: boolean) {
    const target = document.getElementById('sec-' + id);
    if (!target) return;
    if (!mobile) {
      target.scrollIntoView({ behavior: 'smooth', block: 'start' });
      return;
    }

    // มือถือบางเบราว์เซอร์ปรับ scroll anchoring หลังสารบัญยุบอีกครั้ง
    // จึงจัดตำแหน่งแบบทันทีและตรวจแก้ซ้ำหลัง layout นิ่ง แทน smooth scroll ที่จบคลาดได้
    const align = () => {
      const header = document.querySelector<HTMLElement>('.site-header')?.getBoundingClientRect().height ?? 0;
      const search = this.host.nativeElement.querySelector<HTMLElement>('.searchbar')?.getBoundingClientRect().height ?? 0;
      const toc = this.host.nativeElement.querySelector<HTMLElement>('.toc')?.getBoundingClientRect().height ?? 0;
      const visibleTop = header + search + toc + 12;
      const delta = target.getBoundingClientRect().top - visibleTop;
      if (Math.abs(delta) > 1) {
        // global html ใช้ scroll-behavior:smooth; ค่า behavior:auto จะยังอ้างกฎนั้นและทำให้
        // การแก้ตำแหน่งหลายรอบกลายเป็น animation ซ้อนกัน จึงปิดชั่วคราวให้เลื่อนทันทีจริง
        const root = document.documentElement;
        const previous = root.style.scrollBehavior;
        root.style.scrollBehavior = 'auto';
        window.scrollTo({ top: Math.max(0, window.scrollY + delta), behavior: 'auto' });
        root.style.scrollBehavior = previous;
      }
    };
    align();
    requestAnimationFrame(align);
    window.setTimeout(align, 120);
    window.setTimeout(align, 320);
  }

  chapterCount(group: string) {
    return this.view()?.sections.filter((section) => section.group === group).length ?? 0;
  }

  isChapterOpen(s: SectionView) {
    return this.expandedChapters().has(s.group);
  }

  toggleChapter(s: SectionView) {
    const next = new Set(this.expandedChapters());
    next.has(s.group) ? next.delete(s.group) : next.add(s.group);
    this.expandedChapters.set(next);
  }

  subgroupKey(s: SectionView) {
    return `${s.group}::${s.subgroup}`;
  }

  isSubgroupOpen(s: SectionView) {
    return this.expandedSubgroups().has(this.subgroupKey(s));
  }

  toggleSubgroup(s: SectionView) {
    const key = this.subgroupKey(s);
    const next = new Set(this.expandedSubgroups());
    next.has(key) ? next.delete(key) : next.add(key);
    this.expandedSubgroups.set(next);
  }

  /** พิมพ์ / บันทึก PDF: ล้างไฮไลต์คำค้นก่อน แล้วเปิดหน้าต่างพิมพ์ของเบราว์เซอร์ (หน้าตาตอนพิมพ์อยู่ใน print.scss) */
  print() {
    this.printedAt.set(new Date().toLocaleDateString('th-TH', { day: 'numeric', month: 'long', year: 'numeric' }));
    this.query.set('');
    setTimeout(() => window.print(), 150);
  }

  /** ดาวน์โหลด Excel ทั้งเล่ม (ตารางละ 1 แท็บ) */
  exportExcel() {
    const b = this.book();
    if (b) downloadBook(b);
  }

  /** ดาวน์โหลด Excel เฉพาะตารางเดียว (i = ลำดับหัวข้อ, j = ลำดับเนื้อหาในหัวข้อ) */
  exportTable(i: number, j: number) {
    const b = this.book();
    const s = b?.sections[i];
    const blk = s?.blocks[j];
    if (b && s && blk?.type === 'table') downloadTable(b, s, blk as TableBlock);
  }

  /** กด Ctrl+P เอง ก็ใส่วันที่บนปกให้ */
  onBeforePrint() {
    if (!this.printedAt()) {
      this.printedAt.set(new Date().toLocaleDateString('th-TH', { day: 'numeric', month: 'long', year: 'numeric' }));
    }
  }

  onWindowKey(e: KeyboardEvent) {
    if (e.key === 'Escape' && this.previewImage()) {
      e.preventDefault();
      this.closeImage();
      return;
    }
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'f') {
      const box = this.searchBox()?.nativeElement;
      if (!box) return;
      e.preventDefault();
      box.focus();
      box.select();
    }
  }
}
