# ย่อแบนเนอร์ใต้สไลด์ (แถวที่ 2) — 20 ธ.ค. 2026
- เดิม: รูป Mercedes 2000×1200 (media #153) แสดงเต็มความกว้าง สูง ~720px บน desktop
- ใหม่: ออกแบบเป็นแนวนอน 1600×540 (mercedes-banner-1600x540.jpg) ข้อความซ้าย รถขวา
  - ลบข้อความ/โลโก้จากรูปต้นฉบับด้วย inpaint (inpaint.py) แล้วจัดวางใหม่ + พิมพ์ข้อความใหม่ด้วย Sarabun / Cormorant Garamond (compose.py)
  - อัปโหลดเป็น media #164 (uploads/2026/12/mercedes-motor-expo-2026-1600x540-1.jpg) แล้วเปลี่ยน image_id ของแบนเนอร์ #154 (group 15)
- CSS ใน custom_html-4: `.mz-fixbanner img` เพิ่ม `aspect-ratio:1600/540;object-fit:cover` ให้รูปตำแหน่งนี้สูงคงที่ ถ้าอัปโหลดรูปสัดส่วนอื่นจะครอปตรงกลาง
- mz-banners.php: คำแนะนำขนาดตำแหน่งนี้เปลี่ยนเป็น "1600 × 540 px"
- สำรองก่อนแก้ (บนเซิร์ฟเวอร์): domains/grey-penguin-791157.hostingersite.com/mz-backups/fixbanner-before-20261220.json (option ของแบนเนอร์ #154 + custom_html-4 เดิม)
- คืนค่าเดิม: ในหน้า "แบนเนอร์" เลือกรูปเดิม (#153) ให้แบนเนอร์นี้ และลบ `;aspect-ratio:1600/540;object-fit:cover` ออกจาก custom_html-4
- ไฟล์ชั่วคราวที่ลบได้: mu-plugins/mz-zz-tmp-banner-debug.php (ว่างแล้ว), domains/<site>/mz-tmp-banner.json, domains/<site>/mz-tmp-banner-1600x540.jpg
