# Redesign วิดเจ็ต "ติดตามเรา" (18 ธ.ค. 2026)
- วิดเจ็ต: custom_html-6 ใน colormag_right_sidebar (โค้ดใหม่: follow.html)
- CSS: แทนที่บล็อก .mz-follow เดิม (7 บรรทัด) ใน Additional CSS ด้วย follow.css
- สำรองก่อนแก้: backup-before/custom_html-6.json, backup-before/custom-css-before.css (Additional CSS ทั้งไฟล์)
- ย้อนกลับ: PUT /wp/v2/widgets/custom_html-6 ด้วย instance.raw จาก backup + บันทึก custom-css-before.css ผ่าน customizer_save.py
- ลิงก์โซเชียลยังเป็น href="#" (เหมือนเดิม) รอ URL จริง
