# SEO (mz-seo 1.0.0) (20 ธ.ค. 2026)
- ไฟล์บนเว็บ: wp-content/mu-plugins/mz-seo.php (สำเนา: mu-plugins/mz-seo.php)
- เปิด/ปิด: Package Control การ์ด "SEO" (Package Control 1.3.0) ตั้งค่า/เติมย้อนหลัง: Package Control > SEO (admin.php?page=mz-seo)

| โหมด | ผล |
|---|---|
| เปิด + AI อัตโนมัติ (ค่าเริ่มต้น) | ใส่แท็ก SEO ทุกหน้า บทความที่เผยแพร่/ตั้งเวลาโดยยังไม่มีคำอธิบาย AI Writer เขียนให้เบื้องหลังใน ~1 นาที (WP-Cron `mz_seo_generate`) |
| เปิด | ใส่แท็ก SEO ทุกหน้า AI เขียนเฉพาะตอนกดปุ่ม |
| ปิด | ไม่ใส่อะไร (AI Writer ยังใส่ meta description ของบทความที่มันเขียนเหมือนเดิม) |

## ทำอะไรบ้าง
- `<meta name="description">` บทความ: `_mz_seo_desc` > `_mz_ai_seo_desc` (AI Writer เขียนตอนสร้างบทความ) > excerpt > ต้นบทความ ตัดที่ 160 ตัวอักษร
  หน้าแรก: ช่อง "คำอธิบายหน้าแรก" หรือคำโปรยเว็บ; หมวด: คำอธิบายหมวด หรือ "รวม<หมวด> ล่าสุดจาก MZ Thailand"
  เมื่อเปิดอยู่ จะถอด meta ของ AI Writer ออก (`remove_action`) จึงไม่มี 2 แท็กซ้ำ
- Open Graph + Twitter card: ภาพปก (ภาพแรกในเนื้อหา / ภาพเริ่มต้นในตั้งค่า / ไอคอนเว็บ) พร้อมขนาด, article:published/modified_time, section, tag (ไม่รวมแท็ก joomla-migrated)
- JSON-LD: บทความ = NewsArticle + BreadcrumbList + Organization; หน้าแรก = WebSite (SearchAction) + Organization
- Sitemap ของ WordPress (`/wp-sitemap.xml`): ถอด sitemap ผู้ใช้ (ไม่เปิดเผยชื่อบัญชี) และแท็ก, ใส่ lastmod ทุกบทความ
- ไม่แตะ robots.txt / การล็อกเว็บ / canonical (WordPress ใส่ canonical เองอยู่แล้ว)
- ถ้ามี Yoast หรือ Rank Math ไม่ใส่แท็กซ้ำ

## AI เขียนคำอธิบาย
- ใช้ API key ของ AI Writer และโมเดลเล็ก (Haiku 5.5, effort low, ไม่เปิด thinking) ส่งหัวข้อ หมวด และต้นบทความ 1,500 ตัวอักษร ตอบเป็น JSON
  ราคา $0.10/$0.50 ต่อล้าน token ประมาณ 0.01-0.05 บาทต่อบทความ ไม่นับโควตาบทความของ AI Writer จำกัดวันละ 300 ครั้ง ยอดสะสมใน option `mz_seo_usage`
- ข้อความที่ผู้ใช้เห็นเรียกว่า "AI Writer" ไม่มีชื่อผู้ให้บริการ AI
- ถ้า Package Control ตั้ง "AI เขียนบทความ" = ปิด ส่วน AI ของไฟล์นี้ปิดด้วย; "เฉพาะผู้ดูแลเว็บ" = ปุ่มในหน้าแก้ไขบทความเห็นเฉพาะผู้ดูแล
- กล่อง "SEO" ในหน้าแก้ไขบทความ: ช่องคำอธิบาย ตัวนับตัวอักษร ตัวอย่างผลค้นหา และปุ่ม "ให้ AI Writer เขียน" (ใช้หัวข้อ/เนื้อหาที่กำลังแก้ ยังไม่บันทึกจนกดอัปเดต)
- เติมย้อนหลัง: ปุ่ม "บทความที่ย้ายมาจากเว็บเดิม" (แท็ก joomla-migrated) และ "ทุกบทความที่ยังไม่มี" ทำทีละ 4 บทความจนครบ กดหยุดได้
  ข้ามบทความที่มี `_mz_seo_desc` หรือ `_mz_ai_seo_desc` แล้ว ไม่ทับของเดิม; ปัญหาทั้งระบบ (key ผิด เครดิตหมด 429) หยุดทั้งชุด;
  บทความที่ AI เขียนให้ไม่ได้ จด `_mz_seo_ai_skip` ไว้ไม่หยิบซ้ำ (ลบ meta นี้เพื่อลองใหม่) เขียนแล้วสั่ง `litespeed_purge_post`

## ทดสอบ
- php -l ผ่าน; ทดสอบด้วย stub ของ WordPress 37 กรณีผ่านหมด: แท็กครบ/JSON-LD อ่านได้/กัน `</script>` ในหัวข้อ, หน้าแรกเป็น WebSite,
  meta ของ AI Writer ไม่ซ้ำ, sitemap, นับบทความ, เติมย้อนหลัง 2 บทความที่ย้ายมา (ข้ามที่เขียนเองและที่ AI Writer เขียน), 401 หยุดชุด,
  API ไม่รับ thinking disabled แล้วลองใหม่, refusal จด skip, เผยแพร่แล้วตั้ง cron ครั้งเดียว, โหมดเปิด/ปิด, การ์ด Package Control บันทึก/ปฏิเสธค่ามั่ว,
  ปิด AI ใน Package Control แล้ว AI ใช้ไม่ได้, กล่องในบทความบันทึก/ตรวจ nonce, หน้าตั้งค่า render ได้
- ยังไม่ได้ยิง API จริง (ทำหลัง deploy ด้วยปุ่มในหน้าแก้ไขบทความ 1 บทความก่อนเติมทั้งชุด)

## ถอนการติดตั้ง
ลบ mz-seo.php (การ์ดขึ้น "ไม่ได้ติดตั้ง" AI Writer กลับมาใส่ meta ของมันเอง) คำอธิบายที่เขียนไว้ยังอยู่ใน post meta; ลบ option `mz_seo`, `mz_seo_usage` ได้ถ้าต้องการ

## Deploy 20 ธ.ค. 2026 22:2x น.
- merge PR #13 (merge commit 062c93c) อัปโหลด mz-seo.php 1.0.0 (49,914 B ตรงกับ main) และ mz-control-panel.php 1.3.0
- mz-control-panel.php บนเว็บมีการ์ดคุกกี้ PDPA จาก branch cookie consent ที่ยังไม่ merge จึงอัปโหลดเป็นไฟล์รวม (main 1.3.0 + การ์ดคุกกี้) 29,463 B
  เมื่อ merge branch cookie consent ให้รวมการ์ดทั้งสองไว้ด้วยกัน
- สำรองก่อนแก้: domains/grey-penguin-791157.hostingersite.com/mz-backups/mz-control-panel-1.2.0-live-before-seo-20261220.php (นอก public_html)
- ตรวจหลัง deploy: wp-cron.php ตอบ 200, หน้าแรกมี og/WebSite, บทความมี description 1 แท็ก (ไม่ซ้ำกับของ AI Writer) + og:image ขนาดจริง + NewsArticle/BreadcrumbList/Organization,
  wp-sitemap.xml เหลือ posts/pages/category และมี lastmod
- tag seo-v1.0.0 push ไม่ผ่าน (proxy ปฏิเสธ) ต้องสร้างเองใน GitHub ที่ commit 062c93c
- ย้อนกลับ: ลบ mu-plugins/mz-seo.php และนำไฟล์สำรองกลับไปเป็น mu-plugins/mz-control-panel.php
