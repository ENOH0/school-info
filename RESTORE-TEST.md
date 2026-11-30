# วิธีทดสอบกู้คืนระบบแบบแยกจาก Local จริง

เอกสารนี้ใช้กับ XAMPP 8.2 ในเครื่องนี้ การทดสอบต้องใช้ชื่อที่ลงท้าย `restore_test` เท่านั้น เพื่อไม่ให้แตะฐาน `school_info` และเว็บ `school-info` ที่ใช้งานจริง

## สิ่งที่ต้องเตรียม

- เปิด Apache และ MySQL ของ `C:\xampp8.2`
- สร้างไฟล์สำรองทั้งระบบจากหน้า `สำรองข้อมูล` หรือใช้ไฟล์ใน `C:\xampp8.2\school-info-backups`
- โค้ดโครงการอยู่ที่ `C:\Users\Admin\Desktop\school-info\school-info-web`

## ขั้นตอน

1. สร้างฐาน `school_info_restore_test` ด้วย utf8mb4 และ Import `server/database/install.sql`
2. Build Angular ด้วย base href สำหรับเว็บทดสอบ:

   `npm.cmd run build -- --base-href /school-info-restore-test/`

3. สร้าง `C:\xampp8.2\htdocs\school-info-restore-test` แล้วคัดลอกผล Build, `server/api`, `.htaccess`, `uploads/.htaccess` และ `raw-uploads/.htaccess`
4. สร้าง `api/config.php` ของชุดทดสอบ โดยกำหนด `DB_NAME` เป็น `school_info_restore_test`
5. โหลด JSON จากไฟล์สำรอง แล้วเรียก `restore_backup_payload()` จาก `api/database-backup-lib.php` ของชุดทดสอบ
6. เปรียบเทียบทุกตารางกับไฟล์สำรอง และตรวจ SHA-256 ของรูปกับเอกสารดิบทุกไฟล์
7. เปิด `http://127.0.0.1/school-info-restore-test/` และเข้าสู่ระบบด้วยบัญชีเดียวกับ Local
8. ตรวจ `api/check.php`, หน้าเล่ม, ประวัติการแก้ไข, รูป และข้อมูลดิบ

## เกณฑ์ผ่าน

- จำนวนและข้อมูลใน `departments`, `terms`, `users`, `topics`, `records`, `raw_documents` และ `audit_logs` ตรงกับไฟล์สำรอง
- hash ของรูปและเอกสารดิบตรงทุกไฟล์
- หน้าเว็บและ API ตอบสถานะ 200
- `api/check.php` แสดง “พร้อมใช้งาน”
- รูปเปิดได้ และ URL ตรงของ `raw-uploads` ต้องถูกปฏิเสธด้วยสถานะ 403

## หลังตรวจเสร็จ

เก็บชุดทดสอบไว้ตรวจด้วยตาก่อนได้ เมื่อต้องการลบ ให้ลบเฉพาะฐาน `school_info_restore_test` และโฟลเดอร์ `C:\xampp8.2\htdocs\school-info-restore-test` ห้ามลบชื่อที่ไม่มีคำว่า `restore_test`
