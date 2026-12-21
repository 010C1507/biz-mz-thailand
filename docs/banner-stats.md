# สถิติแบนเนอร์ (option เสริม) — 19 ธ.ค. 2026
- ไฟล์บนเว็บ: wp-content/mu-plugins/mz-banner-stats.php (สำเนา: mz-banner-stats.php)
- เมนู: wp-admin > แบนเนอร์ > สถิติ (admin.php?page=mz-banner-stats)
- เปิด/ปิด (เฉพาะ Administrator) 3 โหมด เก็บใน option `mzb_stats_enabled`:
  - `0` ปิด: ไม่นับ ลูกค้าไม่เห็นเมนู (ข้อมูลเก่ายังอยู่)
  - `hidden` เก็บข้อมูลแต่ซ่อนจากลูกค้า: นับยอด เห็นเฉพาะผู้ดูแลเว็บ  <- ค่าที่ตั้งไว้ตอนติดตั้ง
  - `1` เปิดให้ลูกค้าเห็น: ผู้จัดการแบนเนอร์ (บรรณาธิการ + ผู้ใช้ mz-thailand) เห็นเมนู "สถิติ" และยอด 30 วันในแต่ละแถวของหน้าจัดการแบนเนอร์
- ข้อมูล: ตาราง wp_mzb_stats (day, ad_id, views, clicks) สะสมรายวันตามเวลาไทย
- การนับ: mark กรอบแบนเนอร์ด้วย data-mzb (filter advanced-ads-wrapper-attributes-ad) แล้วสคริปต์ท้ายหน้าส่งยอดไป POST /wp-json/mzb/v1/t
  - ยอดเห็น = แบนเนอร์อยู่บนจอ >= 50% (IntersectionObserver) นับ 1 ครั้ง/แบนเนอร์/การเปิดหน้า
  - ยอดคลิก = กดลิงก์ในแบนเนอร์
  - ไม่นับคนที่ล็อกอิน และ User-Agent ที่เป็นบอท; รับเฉพาะ id ที่เป็นแบนเนอร์ Advanced Ads จริง
- รายงาน: เลือกช่วงวัน (7/30/90 วัน เดือนนี้ เดือนก่อน หรือกำหนดเอง), กราฟรายวัน, ตารางแยกแบนเนอร์, ดูรายแบนเนอร์, Export CSV (มี BOM ให้ Excel อ่านไทยได้), พิมพ์/บันทึก PDF
- แก้ mz-banners.php (1.0.0 -> 1.1.0): positions() เป็น public, เพิ่ม hook mz_banners_after_help และ filter mz_banners_row_badge
  สำรองก่อนแก้: backup-before/mz-banners.php
- ทดสอบฝั่งเซิร์ฟเวอร์แล้ว (19 ธ.ค.): mark ได้ครบ, endpoint นับถูก, บอท/ id มั่วไม่ถูกนับ, หน้ารายงานแสดงได้ แล้วล้างข้อมูลทดสอบออก
- ถอนการติดตั้ง: ลบ mz-banner-stats.php (หน้าจัดการแบนเนอร์ยังทำงานปกติ) แล้ว DROP TABLE wp_mzb_stats ถ้าไม่ต้องการข้อมูล

## 1.2.0 (20 ธ.ค. 2026)
- ถ้ามีแบนเนอร์คุกกี้ (mz-cookie-consent) ตัวนับจะรอให้ผู้เข้าชมยินยอมหมวด "สถิติ" ก่อนเริ่มนับ ไม่มีปลั๊กอินนั้นก็นับทันทีแบบเดิม

## v1.3.0 (21 ธ.ค. 2026)
- นับแบนเนอร์จากปลั๊กอินอื่นได้ (filter `mzb_valid_ids`, `mzb_extra_ads`, `mzb_ad_info`, `MZ_Banner_Stats::totals()`) ใช้กับแบนเนอร์ลอยข้างจอ ดู [side-banners.md](side-banners.md)
