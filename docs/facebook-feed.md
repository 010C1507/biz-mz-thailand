# Facebook feed บนหน้าแรก (18 ธ.ค. 2026)
- ปลั๊กอิน: Smash Balloon Custom Facebook Feed (custom-facebook-feed) 4.18.0 ตัวฟรี, เปิดใช้งานแล้ว
- วิดเจ็ต: custom_html-10 ใน colormag_front_page_content_bottom_section ต่อจาก custom_html-9 (ข่าวล่าสุด) — เปิดแสดงแล้ว
- เพจที่เชื่อม: Mr.Cappuccino (id 276021339140959) = Smash Balloon source 1, feed 1 (ผู้ใช้ยืนยันให้ใช้เพจนี้)
- ซ่อน header/likebox ของปลั๊กอิน, มือถือแสดง 3 โพสต์ เดสก์ท็อป 5 โพสต์ (3 คอลัมน์)
  เนื้อหา: widget-custom_html-10.html (มี <style> ของ .mz-fbfeed อยู่ในวิดเจ็ตเอง ใช้ตัวแปร --mz-* จึงสลับสว่าง/มืดตามธีม)
- ใช้ shortcode [custom-facebook-feed feed=1] — ส่วนนี้ซ่อนอัตโนมัติจนกว่าจะมีโพสต์ (.mz-fbfeed:not(:has(.cff-item)))
- ลิงก์เพจ: https://www.facebook.com/share/1Vr5B11ZJC/ ใส่ใน "ไปที่เพจ" (custom_html-10) และปุ่ม Facebook ใน "ติดตามเรา" (custom_html-6, สำรองเดิม: backup-before/custom_html-6.json)
- สำรองก่อนแก้: backup-before/ (widgets.json, sidebars.json, custom-css-before.css) — Additional CSS ไม่ได้ถูกแก้
- ย้อนกลับ: PUT /wp/v2/sidebars/colormag_front_page_content_bottom_section ด้วยรายการเดิมจาก sidebars.json แล้วปิด/ลบปลั๊กอิน
