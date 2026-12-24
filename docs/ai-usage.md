# AI Usage Monitor (mz-ai-usage 1.0.0)
- ไฟล์: wp-content/mu-plugins/mz-ai-usage.php
- เมนู: wp-admin > AI เขียนบทความ > AI Usage Monitor (admin.php?page=mz-ai-usage) เฉพาะผู้ดูแล (manage_options)
- แสดง: ค่าใช้จ่ายประมาณการเดือนที่เลือก (บาท/USD + แถบงบถ้าตั้งไว้), จำนวนครั้งที่เรียก/ล้มเหลว, โทเคนเข้า/ออก, จำนวนภาพ Gemini,
  โควตาบทความของ AI Writer, กราฟค่าใช้จ่ายรายวัน, ตารางแยกโมเดลและฟีเจอร์, ประวัติการเรียกล่าสุด, ดาวน์โหลด CSV รายเดือน
- วิธีนับ: ดัก action `http_api_debug` เฉพาะ api.anthropic.com, generativelanguage.googleapis.com, api.unsplash.com
  อ่าน usage จากผลตอบกลับ (ไม่แก้ mz-ai-writer.php / mz-seo.php) ฟีเจอร์ดูจาก AJAX action / cron hook ที่กำลังทำงาน
  ไม่เก็บ prompt เนื้อบทความ หรือ API key; เริ่มนับตั้งแต่ติดตั้ง (ไม่มีข้อมูลย้อนหลัง)
- เก็บข้อมูล: option `mz_ai_usage_log` (ไม่ autoload) สรุปรายวัน 400 วัน + ประวัติ 200 ครั้ง; ตั้งค่าใน option `mz_ai_usage_cfg`
- ราคา: ตั้งในหน้า monitor (USD/ล้านโทเคน ต่อโมเดล, $/ภาพ Gemini, USD→THB, งบต่อเดือน) ค่าเริ่มต้นเป็นค่าประมาณ ต้องตรวจกับหน้าราคาจริงของผู้ให้บริการ
  คำนวณตอนบันทึกด้วยราคาขณะนั้น; cache อ่าน = 0.1x, cache เขียน = 1.25x ของราคา input; โมเดลที่ไม่มีในตารางราคา = นับครั้ง/โทเคนแต่ค่าใช้จ่าย 0
- ถอนการติดตั้ง: ลบ mz-ai-usage.php แล้วลบ option ทั้งสองได้
- ทดสอบ: php -l ผ่าน; จำลองผลตอบกลับ Claude/Gemini/โฮสต์อื่น ได้ยอดและค่าใช้จ่ายถูก, โฮสต์อื่นไม่ถูกนับ; ยังไม่ได้ทดสอบหน้า render บน WordPress จริง
