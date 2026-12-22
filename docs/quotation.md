# หน้าคิดค่าบริการ / ใบเสนอราคา (22 ธ.ค. 2026)
- เมนู wp-admin > "ใบเสนอราคา" (เฉพาะ Administrator) แสดงเครื่องมือใน iframe มีปุ่มเปิดเต็มหน้าจอ
- ไฟล์: wp-content/mu-plugins/mz-quotation.php + โฟลเดอร์ mz-quotation/quotation.html (ต้นฉบับ HTML เดี่ยว)
- เนื้อหา HTML ส่งผ่าน admin-post.php?action=mz_quotation_view ตรวจสิทธิ์ + nonce (คนนอกเปิดไม่ได้)
- ค่าที่กรอกเก็บใน localStorage ของเบราว์เซอร์ ไม่เก็บบนเซิร์ฟเวอร์ พิมพ์/PDF ได้ด้วยปุ่มในหน้า
- แก้ราคา/รายการ: แก้ค่า DEFAULT ใน quotation.html
- ถอนการติดตั้ง: ลบ mz-quotation.php และโฟลเดอร์ mz-quotation/
