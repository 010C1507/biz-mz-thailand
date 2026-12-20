# ล็อกเว็บด้วยรหัสผ่าน (18 ธ.ค. 2026)
- วิธี: HTTP Basic Auth ใน .htaccess (บล็อก `# BEGIN/END MZ SITE LOCK` บนสุดของไฟล์) ทุก URL รวมรูปและ wp-admin ต้องใส่รหัสก่อน
- ชื่อผู้ใช้: `mz` รหัสผ่าน: ตามที่เจ้าของเว็บตั้ง (ไม่เก็บไว้ในไฟล์นี้)
- ไฟล์รหัส (hash): domains/grey-penguin-791157.hostingersite.com/.htpasswd (อยู่นอก public_html)
- ยกเว้น wp-cron.php เพื่อให้โพสต์ตั้งเวลายังทำงาน
- เปิด/ปิด: wp-admin > แถบด้านบน "🔒 เว็บล็อกอยู่ / 🔓 เว็บเปิดอยู่" หรือ เครื่องมือ > ล็อกเว็บ
  (ไฟล์ wp-content/mu-plugins/mz-site-lock.php สำเนา: mz-site-lock.php)
- เปลี่ยนรหัส: สร้าง hash ใหม่ `openssl passwd -apr1` แล้วแทนบรรทัดใน .htpasswd
- ถอนการติดตั้ง: ลบบล็อก MZ SITE LOCK ใน .htaccess แล้วลบ mz-site-lock.php (สำรอง .htaccess เดิม: backup-before/htaccess-before.txt)
