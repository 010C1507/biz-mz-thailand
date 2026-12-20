# พื้นหลังแบบมีพื้นผิว premium (mz-background.php)

- ไฟล์: wp-content/mu-plugins/mz-background.php (เวอร์ชัน 1.0.0) พิมพ์ `<style id="mz-premium-bg">` ใน wp_head ลำดับ 103 ต่อจาก Additional CSS และ mz-compact-footer
- แทนพื้นสีเรียบ (`--mz-bg`) ด้วย 3 ชั้น ซ้อนกันอยู่ "หลัง" เนื้อหาทั้งหมด (position:fixed, z-index:-1 จึงไม่เลื่อนตามหน้า ไม่บังการคลิก):
  1. แสงสีแบรนด์จาง ๆ: แดง #e30613 มุมซ้ายบน, ส้ม #f39200 มุมขวาล่าง, แสงเย็นมุมขวาบน
  2. เกรนละเอียด (SVG feTurbulence) ให้ความรู้สึกเหมือนกระดาษ/สีพ่นด้าน
  3. ลายทอคาร์บอน (twill 10px) ชัดที่ขอบจอ จางลงหลังคอลัมน์เนื้อหา; มือถือใช้ลายเต็มจอแต่จางลง 40%
- โหมดสว่าง: พื้นเทาอ่อนเดิม + ลายทอเข้มจาง ๆ เหมือนผ้าลินิน/คาร์บอนขาว
  โหมดมืด: พื้นดำเดิม + ลายคาร์บอนเงาสว่าง/เงามืด แสงแดงชัดขึ้น
  สลับตาม `html[data-theme="dark"]` (ปุ่มพระอาทิตย์/พระจันทร์เดิม) ไม่ต้องตั้งค่าอะไรเพิ่ม
- ไม่มีไฟล์ภาพ ไม่มี request เพิ่ม (SVG ฝังใน CSS) ซ่อนตอนพิมพ์
- ทำให้ body, #page, .cm-content, .advertisement_above_footer, .mz-adslider-wrap โปร่งใส เพื่อให้เห็นพื้นหลัง
  การ์ด/กล่องเนื้อหา (สีขาว/สีเข้ม `--mz-surface`) ยังทึบเหมือนเดิม ตัวหนังสือในบทความอ่านง่ายเท่าเดิม
- ปรับความเข้มได้ที่ตัวแปรในไฟล์: `--mzbg-glow-a/b/c` (แสง), `--mzbg-weave-op` (ลายทอ), ค่าท้ายของ feColorMatrix ใน `--mzbg-grain` (เกรน)
- ถอนการติดตั้ง: ลบ mz-background.php พื้นหลังกลับเป็นสีเรียบทันที (ล้างแคช LiteSpeed/Hostinger)
- ภาพ: docs/img/premium-bg/ (compare-light, compare-dark = ก่อน|หลัง, after-mobile = สว่าง|มืด, after-desktop-light/dark)
- ทดสอบ (20 ธ.ค. 2026): ใส่ CSS นี้บนหน้าเว็บจริงผ่าน Chromium ที่ 1440px และ 390px ทั้งสองโหมด หน้าแรกและหน้าบทความ
  พื้นหลังอยู่หลังรูป/การ์ด/ป๊อปอัปคุกกี้ ไม่บังเนื้อหา

## Deploy 20 ธ.ค. 2026 21:5x น.
- merge PR #10 (merge commit fd908c3) แล้วอัปโหลด mz-background.php 1.0.0 ไป wp-content/mu-plugins/ (ไฟล์ใหม่ ไม่มีของเดิมให้สำรอง) ขนาด 4,801 ไบต์ตรงกับใน repo ล้างแคช Hostinger
- ตรวจหลัง deploy: หน้าแรกมี `<style id="mz-premium-bg">` และ body::before/::after เป็น position:fixed ทั้งโหมดสว่าง มืด และมือถือ ป๊อปอัปคุกกี้ยังอยู่ด้านบน
- tag premium-bg-v1.0.0 push ไม่ผ่าน (proxy ปฏิเสธ) ต้องสร้างเองใน GitHub ที่ commit fd908c3
- ย้อนกลับ: ลบ mu-plugins/mz-background.php
