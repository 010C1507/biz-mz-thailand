# AI เขียนบทความ (20 ธ.ค. 2026)
- ไฟล์บนเว็บ: wp-content/mu-plugins/mz-ai-writer.php (สำเนา: mz-ai-writer.php)
- เมนู: wp-admin > "AI เขียนบทความ" (admin.php?page=mz-ai-writer) ใครเขียนบทความได้ (edit_posts) ใช้ได้
  ตั้งค่า: "AI เขียนบทความ > ตั้งค่า" (admin.php?page=mz-ai-writer-settings) เฉพาะผู้ดูแล (manage_options)
- ขั้นตอน (AJAX ทีละขั้น กัน timeout; PHP max_execution_time = 360):
  1. mz_ai_write: Claude Messages API (HTTP ตรง, anthropic-version 2026-10-21, structured output json_schema,
     effort ตามตั้งค่า, Opus/Sonnet ใส่ fallbacks "default" + beta server-side-fallback-2026-07-01)
     ได้ title, slug, excerpt, seo_description, tags, intro, sections, conclusion, images[], review_notes
     เก็บผลใน transient mz_ai_job_<id> 2 ชม.
  2. mz_ai_image (ทีละภาพ): Gemini generateContent (v1beta, responseModalities IMAGE, imageConfig.aspectRatio;
     ถ้า 400 ลองใหม่ไม่ใส่ imageConfig) หรือ Unsplash search (แจ้ง download_location + เครดิตช่างภาพ)
     ย่อเหลือกว้าง 1600px แปลง WebP เข้าคลังสื่อ ใส่ alt และ caption
  3. mz_ai_create: สร้างบทความเป็น block (paragraph/heading/list/image) ภาพแรก = ภาพปก
     ภาพอื่นกระจายหลังหัวข้อ ตั้งหมวด แท็ก excerpt; draft หรือ publish (publish ต้องมีสิทธิ์ publish_posts) แล้วล้างแคช LiteSpeed
- Meta: _mz_ai_generated (ชื่อโมเดล), _mz_ai_seo_desc (ออกเป็น <meta name="description"> ถ้าไม่มี Yoast/RankMath),
  _mz_ai_review_notes (แสดงในกล่อง "เขียนโดย AI — ควรตรวจ" ด้านข้างหน้าแก้ไข)
- key: option mz_ai_writer (autoload=no) หรือค่าคงที่ใน wp-config: MZ_AI_ANTHROPIC_KEY, MZ_AI_GEMINI_KEY, MZ_AI_UNSPLASH_KEY
- ทดสอบบนเซิร์ฟเวอร์ (20 ธ.ค.) ผ่าน mu-plugin ชั่วคราวบน wp-cron.php: หน้าเขียน/ตั้งค่า render ไม่มี warning,
  ไม่มี key = แจ้งเตือนไทย, key ปลอม = ไปถึง API จริงและแจ้ง "API key ไม่ถูกต้อง", บันทึกภาพ PNG 2000px -> WebP 1600px,
  สร้างฉบับร่างจากงานจำลอง: หมวด/แท็ก/ภาพปก/block ถูกต้อง, HTML ใน input ถูก escape, กล่องตรวจขึ้น
  แล้วลบบทความ ภาพ และแท็กทดสอบออกหมด ยังไม่ได้ทดสอบกับ API จริง (ยังไม่มี key)
  ไฟล์ทดสอบที่ถูกล้างเป็นไฟล์ว่าง ลบทิ้งได้: mu-plugins/mz-zz-test-aiwriter.php,
  domains/<site>/mz-test-aiwriter.json, mz-test-aiwriter-writer.html, mz-test-aiwriter-settings.html
- ถอนการติดตั้ง: ลบ mz-ai-writer.php (บทความ/ภาพที่สร้างแล้วอยู่ครบ) แล้วลบ option mz_ai_writer

## v1.1.0 (20 ธ.ค. 2026): จำกัดจำนวนครั้งต่อเดือน + เครดิตคงเหลือ
- ตั้งค่า: "AI เขียนบทความ > ตั้งค่า" หัวข้อ "จำนวนครั้งต่อเดือน" (option mz_ai_writer['monthly_limit'], ค่าเริ่มต้น 30, 0 = ไม่จำกัด)
  แสดงยอดใช้เดือนนี้ และปุ่ม "รีเซ็ตเป็น 0" (admin_post mz_ai_reset_usage)
- นับ 1 ครั้งต่อบทความที่ Claude เขียนสำเร็จ (เรียก API ล้มเหลว/key ผิด ไม่นับ, ภาพไม่นับแยก)
  เก็บใน option mz_ai_writer_usage = month (Y-m ตามเวลาเว็บ), count, log 100 รายการล่าสุด (เวลา ผู้ใช้ ชื่อบทความ)
  ขึ้นเดือนใหม่ = นับใหม่อัตโนมัติ
- หน้าเขียน: กล่องเครดิตคงเหลือ (ตัวเลข/แถบ สีน้ำเงิน, เหลือ ≤5 สีเหลือง, หมด สีแดง) อัปเดตทันทีหลังเขียนเสร็จ
  เครดิตหมด = ปุ่มกดไม่ได้ และฝั่งเซิร์ฟเวอร์ปฏิเสธพร้อมข้อความไทย
- ทดสอบบนเซิร์ฟเวอร์: ครบ 30 ถูกปฏิเสธ, 29 + key ผิดไม่ถูกนับ, นับแล้วเหลือ 0, ยอดเดือนก่อนไม่ถูกนำมานับ,
  ตั้ง 0 = ไม่จำกัด, หน้าเขียน/ตั้งค่าแสดงถูก ไม่มี warning แล้วคืนค่า option เดิมทั้งหมด (key ที่ใส่ไว้ไม่ถูกแตะ)

## v1.1.1 (20 ธ.ค. 2026): ภาพสูงสุด 2 ภาพต่อบทความ
- ตัวเลือกจำนวนภาพเหลือ 1 (ภาพปก) หรือ 2 (ภาพปก + ในเนื้อหา 1) และฝั่งเซิร์ฟเวอร์จำกัดที่ MAX_IMAGES = 2 ด้วย
