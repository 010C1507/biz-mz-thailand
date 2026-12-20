# วิดีโอล่าสุดจาก YouTube บนหน้าแรก (18 ธ.ค. 2026)
- ช่อง: https://www.youtube.com/@evgirlsth (19 ธ.ค. เปลี่ยนจาก @CineMindTH > @mbaautocars > @evgirlsth; ช่องนี้เป็น Shorts เกือบทั้งหมด จึงเปิด shorts="yes" และตัด #แฮชแท็กท้ายชื่อคลิป) ดึงผ่าน RSS ของ YouTube (ไม่ใช้ API key ไม่ใช้ปลั๊กอินภายนอก)
- ไฟล์บนเว็บ: wp-content/mu-plugins/mz-youtube.php (สำเนา: mz-youtube.php) ให้ shortcode
  [mz_youtube handle="evgirlsth" count="6" shorts="yes"]  (shorts="yes" เพื่อรวม Shorts, ค่าเริ่มต้นตัด Shorts ออก)
- เซิร์ฟเวอร์หา channel ID จาก @handle เอง แล้วเก็บไว้ใน option; ฟีดแคช 1 ชั่วโมง ถ้า YouTube ล่มจะแสดงชุดล่าสุดที่ดึงได้
- วิดเจ็ต: custom_html-11 ใน colormag_front_page_content_bottom_section ต่อจาก custom_html-10 (Facebook feed)
  เนื้อหา: widget-custom_html-11.html (มี <style> ของ .mz-ytfeed ใช้ตัวแปร --mz-* จึงสลับสว่าง/มืดตามธีม)
- กดภาพเพื่อเล่นในหน้าเว็บ (youtube-nocookie), กดชื่อเพื่อเปิดบน YouTube
- เดสก์ท็อป 6 คลิป (คลิปแรกใหญ่), มือถือ 4 คลิป
- เปลี่ยนช่อง: แก้ handle ใน shortcode และลิงก์ "ไปที่ช่อง" ในวิดเจ็ต
- สำรองก่อนแก้: backup-before/ (sidebar-bottom.json, widgets.json)
- ย้อนกลับ: เอา custom_html-11 ออกจาก sidebar แล้วลบไฟล์ mz-youtube.php
