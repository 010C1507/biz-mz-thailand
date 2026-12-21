# เปิด/ปิด ส่วน YouTube และ Facebook บนหน้าแรก (19 ธ.ค. 2026)
- ไฟล์บนเว็บ: wp-content/mu-plugins/mz-home-sections.php (สำเนา: mz-home-sections.php)
- เมนู: wp-admin > "ส่วนหน้าแรก" (admin.php?page=mz-home-sections) อยู่ถัดจากเมนู "แบนเนอร์"
- สิทธิ์: คนเดียวกับที่จัดการแบนเนอร์ได้ (cap `mz_manage_banners` = ผู้ดูแล, บรรณาธิการ, ผู้ใช้ mz-thailand)
- มีสวิตช์ 2 ตัว เก็บใน option `mz_home_sections` = array('youtube' => 0|1, 'facebook' => 0|1) ค่าเริ่มต้น = เปิดทั้งคู่
  - YouTube = วิดเจ็ต custom_html-11 (หรือวิดเจ็ตที่มี `[mz_youtube`)
  - Facebook = วิดเจ็ต custom_html-10 (หรือวิดเจ็ตที่มี `[custom-facebook-feed`)
- วิธีซ่อน: filter `widget_display_callback` คืนค่า false เฉพาะหน้าเว็บ ไม่ได้แก้/ลบวิดเจ็ต ไม่ได้แก้ไฟล์อื่น
  ปิดแล้วเปิดกลับ ทุกอย่าง (ช่อง YouTube, เพจ Facebook, สไตล์) กลับมาเหมือนเดิม
- เมื่อสลับ ระบบสั่ง `litespeed_purge_all` ให้หน้าเว็บที่แคชไว้สร้างใหม่ทันที
- หน้าตั้งค่าแสดงช่อง YouTube และลิงก์เพจ Facebook ปัจจุบัน และเตือนถ้าหาวิดเจ็ตไม่เจอ
- ทดสอบฝั่งเซิร์ฟเวอร์แล้ว (19 ธ.ค.) ผ่าน mu-plugin ชั่วคราวบน wp-cron.php: ลองครบ 4 แบบ (เปิด/ปิด แต่ละส่วน)
  ส่วนที่ปิดหายจาก sidebar หน้าแรกจริง ส่วนอื่นยังอยู่, หน้าตั้งค่า render ได้ไม่มี error, ผู้ใช้ mz-thailand มีสิทธิ์
  แล้วคืนค่าเดิม (ยังไม่เคยตั้ง = เปิดทั้งคู่) ไฟล์ทดสอบถูกล้างเป็นไฟล์ว่าง:
  mu-plugins/mz-zz-test-homesections.php และ domains/<site>/mz-test-homesections.json ลบทิ้งได้
- สำรองก่อนแก้: ไม่มีไฟล์/วิดเจ็ตเดิมที่ถูกแก้ (สำรองวิดเจ็ตเดิมอยู่ที่ ../youtube-feed/backup-before และ ../facebook-feed/backup-before)
- ถอนการติดตั้ง: ลบไฟล์ mz-home-sections.php ทั้งสองส่วนกลับมาแสดง แล้วลบ option `mz_home_sections` ได้ถ้าต้องการ

## v1.1.0 (20 ธ.ค. 2026): แก้ลิงก์ YouTube / Facebook ได้จากหน้าเดียวกัน
- แต่ละการ์ดมีช่อง "ลิงก์ช่อง YouTube" / "ลิงก์เพจ Facebook" + ปุ่ม "บันทึกลิงก์" (สิทธิ์เดียวกับสวิตช์)
- YouTube: รับ https://www.youtube.com/@ชื่อ, @ชื่อ, ลิงก์ /channel/UC... (ตัด ?si= ทิ้งเอง)
  เช็กกับ YouTube ก่อนว่าช่องมีจริง แล้วแก้ handle ใน [mz_youtube] + ลิงก์ "ไปที่ช่อง" ใน custom_html-11
  มีช่องติ๊ก "รวมคลิป Shorts" (shorts="yes"/"no") และแจ้งจำนวนคลิปที่ดึงได้ ถ้า 0 คลิปจะเตือนให้ติ๊ก Shorts
- Facebook: รับลิงก์ facebook.com / fb.com / fb.me (บังคับ https) แก้ลิงก์ "ไปที่เพจ" ใน custom_html-10
  หมายเหตุ: โพสต์ที่แสดงมาจากเพจที่เชื่อมใน Smash Balloon (ตอนนี้ Mr.Cappuccino) ช่องนี้เปลี่ยนแค่ลิงก์
  ถ้าจะเปลี่ยนเพจที่ดึงโพสต์ต้องเชื่อมเพจใหม่ใน Facebook Feed (ต้องล็อกอิน Facebook ของผู้ดูแลเพจ)
- ทั้งสองแบบแก้ปุ่มในกล่อง "ติดตามเรา" (custom_html-6: .mz-follow__btn yt / fb) ให้ตรงกันด้วย
  (ปุ่ม YouTube ในกล่องนี้ยังเป็น href="#" อยู่ จนกว่าจะกดบันทึกลิงก์ YouTube ครั้งแรก)
- ทุกครั้งที่บันทึก เก็บเนื้อหาวิดเจ็ตเดิมไว้ใน option `mz_home_sections_history` (10 ครั้งล่าสุด) แล้วล้างแคช LiteSpeed
- สำรองก่อนติดตั้ง: ทั้ง option widget_custom_html อยู่บนเซิร์ฟเวอร์ (นอก public_html)
  domains/grey-penguin-791157.hostingersite.com/mz-backups/widget_custom_html-before-url-editor-20261220.json
- ทดสอบบนเซิร์ฟเวอร์ (20 ธ.ค.): ลิงก์เดิม = เนื้อหาไม่เปลี่ยนนอกจากปุ่ม YouTube ใน "ติดตามเรา",
  เปลี่ยนช่อง (@CineMindTH?si=..) แก้ shortcode + ลิงก์ถูก ส่วนอื่นของวิดเจ็ตเหมือนเดิม,
  ลิงก์มั่ว/โดเมนอื่นถูกปฏิเสธโดยไม่แก้อะไร, หน้า admin แสดงค่าปัจจุบัน ไม่มี error
  แล้วคืนค่าวิดเจ็ตเดิมทั้งหมด (ตรวจแล้วเหมือนเดิมทุกตัว) และลบประวัติการทดสอบ
- 20 ธ.ค. 2026: ตั้งลิงก์เพจ Facebook เป็น https://www.facebook.com/mzthailand/ ตามที่ผู้ใช้ขอ (ลิงก์ "ไปที่เพจ" + ปุ่มใน "ติดตามเรา")
  ค่าเดิม https://www.facebook.com/share/1Vr5B11ZJC/ อยู่ใน mz_home_sections_history; โพสต์ยังดึงจากเพจ Mr.Cappuccino ใน Smash Balloon

## v1.2.0 (20 ธ.ค. 2026): แสดงโพสต์เพจสาธารณะโดยไม่ต้องเชื่อมบัญชี
- การ์ด Facebook มีตัวเลือก "โพสต์ที่แสดงบนหน้าแรก ดึงมาจาก" (option `mz_home_sections_fbmode`)
  - `embed` = Facebook Page Plugin (iframe facebook.com/plugins/page.php, tabs=timeline) จากลิงก์ "ไปที่เพจ" <- ตั้งไว้ตอนนี้ (เพจ mzthailand)
  - `plugin` = Smash Balloon (เพจที่เชื่อมไว้: Mr.Cappuccino) แบบเดิม
- ทำงานผ่าน filter `widget_text` (priority 5): แทน [custom-facebook-feed] ด้วย iframe ตอนแสดงผล ไม่ได้แก้เนื้อหาวิดเจ็ต
  และเติม class mz-fbfeed--embed ให้ section ไม่ถูกซ่อนด้วยกฎ :not(:has(.cff-item))
- ข้อจำกัดของ Page Plugin: หน้าตาแบบ Facebook (พื้นขาวแม้โหมดมืด), กว้าง 180–500px (จัดกลาง), สูง 640px เลื่อนในกล่อง,
  ต้องใช้ลิงก์เพจจริง (ลิงก์ /share/ ถูกปฏิเสธ), ตัวบล็อกโฆษณา/Safari ป้องกันการติดตามบางตัวอาจซ่อนกล่องนี้, ใช้ได้กับเพจสาธารณะเท่านั้น
- Facebook ยกเลิกปุ่ม Like/Comment ภายนอกเมื่อ 10 ก.พ. 2026 แต่ Page Plugin ยังอยู่ในเอกสารปัจจุบัน
- ทดสอบ (20 ธ.ค.): โหมด plugin ไม่เปลี่ยนอะไร, ลิงก์ /share/ + embed ถูกปฏิเสธ, mzthailand + embed แสดง iframe แทน feed
  ส่วน YouTube ยังอยู่, เซิร์ฟเวอร์เรียก URL ของ Page Plugin ได้ 200 ไม่มี X-Frame-Options และหน้าอ้างถึง mzthailand
- ย้อนกลับเป็นแบบเดิม: เลือก "ปลั๊กอิน Facebook Feed" ในหน้า ส่วนหน้าแรก แล้วกดบันทึกลิงก์

## v1.3.0 (20 ธ.ค. 2026): กล่องโพสต์ Facebook กว้างขึ้นและอ่านง่ายขึ้น (ไม่ต้องล็อกอิน)
- กล่อง Page Plugin ของ Facebook กว้างได้สูงสุด 500px และแต่งข้างในไม่ได้ จึงให้สคริปต์ขยายทั้งกล่อง (CSS scale)
  ตามความกว้างคอลัมน์ สูงสุด 1.45 เท่า (คอลัมน์หน้าแรก ~780px: กล่องกว้าง ~725px ตัวอักษรใหญ่ขึ้นราว 45%) ยังคมชัดและกดลิงก์ได้
- ความสูงฐาน 600px (เดสก์ท็อปแสดงจริง ~870px) มือถือไม่ขยาย ใช้ความกว้างเท่าคอลัมน์ (180–500px)
- เพิ่มแถบ "ติดตาม @ชื่อเพจ บน Facebook" + ปุ่ม "ติดตามเพจ" ใต้กล่อง ใช้สีธีม (--mz-*) จึงสลับสว่าง/มืดตามเว็บ
  ชื่อเพจได้จากลิงก์ facebook.com/<ชื่อ> ถ้าเป็นลิงก์แบบอื่นใช้คำว่า "เพจของเรา"
- ไม่มี JS: กล่อง 500px กลางหน้าแบบ v1.2.0
- ภาพจำลอง (ใช้กล่องปลอมแทน Facebook เพราะเครื่องทดสอบเข้า facebook.com ไม่ได้): project files car-site/home-sections/fb-wider/preview-mock.jpg
