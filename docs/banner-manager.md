# หน้าจัดการแบนเนอร์แบบง่าย (MZ)
- ไฟล์บนเว็บ: wp-content/mu-plugins/mz-banners.php (สำเนา: mz-banners.php ในโฟลเดอร์นี้)
- เมนูใน wp-admin: "แบนเนอร์" (admin.php?page=mz-banners) สิทธิ์: ผู้ดูแล/บรรณาธิการ + ผู้ใช้ mz-thailand (ผู้เขียน) — แก้รายชื่อที่ const USERS
- ใช้ข้อมูล Advanced Ads เดิม (group 2 สไลด์บน, 9 กลางหน้าแรก, 11 Sidebar, 10 ก่อน Footer)
- สำรองก่อนแก้: backup-before/ (advanced-ads-dump.json, widgets.json)
- การเปลี่ยนแปลงข้อมูลตอนติดตั้ง: แบนเนอร์ #39 เคยใช้ร่วมกันระหว่างสไลด์บนและกลางหน้าแรก -> แยกเป็น #147 สำหรับสไลด์บน (รูป/ลิงก์เดิม)
- ถอนการติดตั้ง: ลบไฟล์ mz-banners.php แบนเนอร์บนหน้าเว็บยังทำงานตามเดิม
- 18 ธ.ค. 2026: เพิ่มตำแหน่ง "แบนเนอร์ใต้สไลด์ (ภาพนิ่ง)" = Advanced Ads group 15, วิดเจ็ต advads_ad_widget-6 ต่อจาก advads_ad_widget-2 ใน colormag_front_page_slider_area;
  สคริปต์ใน custom_html-4 ย้ายวิดเจ็ตนี้ไปไว้ใต้สไลด์ (.mz-fixbanner) — สำรองโค้ดเดิม: backup-before/custom_html-4-before-fixbanner.html

- 19 ธ.ค. 2026: v1.1.0 เพิ่มจุดเชื่อมกับสถิติแบนเนอร์ (ดู ../banner-stats/README.md)
