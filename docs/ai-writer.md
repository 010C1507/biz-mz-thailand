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

## v1.2.0 (20 ธ.ค. 2026): ข่าวต่างประเทศเป็นไทย + เทรนด์วันนี้
- **ข่าวจากลิงก์** (หน้าเขียน > ปุ่ม "🌍 ข่าวจากลิงก์ (ต่างประเทศ)"): วางลิงก์แล้วกด "ดึงเนื้อข่าว" (AJAX mz_ai_fetch)
  เซิร์ฟเวอร์ดึงหน้าเว็บด้วย wp_safe_remote_get ใช้ articleBody ใน JSON-LD ก่อน ถ้าไม่มีเลือกกล่อง article/main ที่มีย่อหน้ามากที่สุด
  (ตัด nav/header/footer/aside/share/related/comments, รองรับ TIS-620/windows-874 ผ่าน iconv) ตัดที่ 20,000 ตัวอักษร
  แอดมินตรวจ/แก้เนื้อข่าวในช่องก่อนกดเขียน ถ้าเว็บดึงไม่ได้ (403, ต้องล็อกอิน, ใช้ JavaScript) วางเนื้อข่าวเองได้
  Claude ได้กติกาเพิ่ม: เรียบเรียงใหม่ไม่แปลตรง, บอกว่าเป็นข่าวต่างประเทศ, แปลงหน่วย, ราคาคงสกุลเงินเดิม
  ท้ายบทความมี "ที่มา: <ลิงก์>" (p.mz-source, rel nofollow) และ meta _mz_ai_source_url นับ 1 เครดิตเหมือนเดิม ไม่ใช้รูปจากต้นฉบับ
- **เทรนด์วันนี้** (กล่องบนหน้าเขียน): ดึง RSS ฟรีตามตั้งค่า (ค่าเริ่มต้น Google Trends ไทย, Google News ไทย, CarNewsChina,
  Paultan, Electrek, Carscoops, InsideEVs) ข่าวไม่เกิน 2 วัน แหล่งละ 15 ข่าว + ชื่อบทความล่าสุด 30 เรื่องของเว็บ (กันซ้ำ)
  ให้ Claude (โมเดลตาม trends_model, effort low) เลือก 6-8 หัวข้อ เก็บใน option mz_ai_trends
  ปุ่ม "เขียนเรื่องนี้": ข่าวต่างประเทศที่มีลิงก์ตรง = เปิดโหมดข่าวจากลิงก์และดึงเนื้อข่าวให้, เรื่องในไทย = เติมหัวข้อ/โครงเนื้อหาให้แอดมินเติมข้อเท็จจริง
  ไม่นับเครดิตบทความ โหมดอัตโนมัติ: wp-cron mz_ai_trends_daily ทุกวัน 06:00 (ข้ามถ้า Package Control ปิด AI)
- ตั้งค่าใหม่ใน option mz_ai_writer: foreign_news ('1'/'0'), trends ('auto'/'manual'/'off'), trends_model, trend_feeds ("ชื่อ | URL" บรรทัดละแหล่ง)
- Package Control 1.2.0: การ์ด "AI: ข่าวต่างประเทศเป็นไทย" และ "AI: เทรนด์วันนี้" (อ่าน/เขียนผ่าน MZ_AI_Writer::feature()/set_feature())
  และกั้น AJAX mz_ai_fetch / mz_ai_trends ให้ตามสิทธิ์ AI เขียนบทความ
- ค่าใช้จ่ายโดยประมาณ: ข่าวจากลิงก์ ~5-7 บาท/บทความ (Opus 5.5), เทรนด์ ~3 บาท/ครั้ง (Opus 5.5) หรือ ~0.1 บาท (Haiku 5.5)

## v1.2.1 (20 ธ.ค. 2026): เทรนด์วันนี้ ดึงได้วันละ 1 ครั้ง
- แทน cooldown 15 นาที: ถ้าวันนี้ (ตามเวลาเว็บ) มีผลเทรนด์แล้ว ปุ่มจะขึ้น "วันนี้ดึงแล้ว" และ AJAX ปฏิเสธ, wp-cron 06:00 ก็ข้ามถ้าวันนี้กดดึงไปแล้ว

## v1.2.2 (20 ธ.ค. 2026): ข้อความสถานะไม่ระบุชื่อผู้ให้บริการ AI
- ขั้นตอนในกล่อง "ความคืบหน้า" ใช้ชื่อ "AI Writer" (กำลังเขียนบทความ / กำลังสร้างภาพ / กำลังบันทึก) แทนชื่อ Claude
- ข้อความ error ที่ขึ้นในกล่องสถานะไม่เอ่ยชื่อ Claude / Gemini / Unsplash (หน้าตั้งค่าของผู้ดูแลยังใช้ชื่อผู้ให้บริการเพื่อใส่ key ให้ถูก)
- เครดิตช่างภาพ Unsplash ใต้ภาพยังคงเดิมตามเงื่อนไขการใช้ภาพ
