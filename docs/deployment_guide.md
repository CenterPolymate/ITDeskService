# 🚀 Production Deployment & Server Maintenance Guide

คู่มือการติดตั้ง, การ Deploy บนเซิร์ฟเวอร์จริง (CloudPanel / NGINX / PHP 8.4) และการตั้งค่างานอัตโนมัติ (Crontab / Scheduler) สำหรับระบบ **ITDeskService**

---

## 📌 สารบัญ (Table of Contents)
- [1. ข้อมูลสภาพแวดล้อมระบบ (System Environment)](#1-ข้อมูลสภาพแวดล้อมระบบ-system-environment)
- [2. การตั้งค่าเซิร์ฟเวอร์ครั้งแรก (Initial Server Setup)](#2-การตั้งค่าเซิร์ฟเวอร์ครั้งแรก-initial-server-setup)
- [3. การตั้งค่างานอัตโนมัติ (Cron Jobs & Scheduled Tasks)](#3-การตั้งค่างานอัตโนมัติ-cron-jobs--scheduled-tasks)
- [4. ขั้นตอนการอัปเดตระบบประจำวัน (Production Update Workflow)](#4-ขั้นตอนการอัปเดตระบบประจำวัน-production-update-workflow)
- [5. การสำรองข้อมูลและการกู้คืน (Backup & Disaster Recovery)](#5-การสำรองข้อมูลและการกู้คืน-backup--disaster-recovery)
- [6. การแก้ปัญหาที่พบบ่อย (Troubleshooting & FAQs)](#6-การแก้ปัญหาที่พบบ่อย-troubleshooting--faqs)

---

## 1. ข้อมูลสภาพแวดล้อมระบบ (System Environment)

- **Control Panel:** CloudPanel 2.x
- **Operating System:** Ubuntu 24.04 LTS (Server `192.168.7.122`, โดเมนภายใน `itdeskservice-demo.com` ผ่าน AD DNS, HTTPS ด้วยใบรับรอง Self-signed หมดอายุ 5 มีนาคม 2029)
- **Web Server:** NGINX
- **PHP Version:** PHP 8.4 (พร้อมส่วนขยาย `pdo_mysql`, `mbstring`, `fileinfo`, `openssl`, `gd`, `zip`, `xml`, `bcmath`)
- **Database:** MySQL 8.4 (Percona Server)
- **Node.js:** ใช้บนเครื่องพัฒนาเท่านั้น (`npm run build` แล้ว commit `public/build`) Server ไม่ต้องรัน npm
- **Site Directory บน CloudPanel:**  
  `/home/itdeskservice-demo/htdocs/itdeskservice-demo.com`
- **ผู้ใช้บน Server:** site user `itdeskservice-demo` (PHP-FPM) และ SSH user `itdeskservice` (Cron, git pull) อยู่กลุ่ม `itdeskservice-demo` เดียวกัน
- **Branch ที่ Deploy:** `ITDeskService`

---

## 2. การตั้งค่าเซิร์ฟเวอร์ครั้งแรก (Initial Server Setup)

### 2.1 โคลนโค้ดและตั้งค่าสิทธิ์ Git
ล็อกอินเข้าสู่เซิร์ฟเวอร์ผ่าน SSH ด้วยผู้ใช้งานของไซต์ (เช่น `itdeskservice-demo`):

```bash
cd /home/itdeskservice-demo/htdocs/itdeskservice-demo.com

# ตั้งค่าสิทธิ์ Git ป้องกันข้อผิดพลาด dubious ownership
git config --global --add safe.directory /home/itdeskservice-demo/htdocs/itdeskservice-demo.com

# ดึงโค้ดล่าสุด
git pull
```

### 2.2 ติดตั้ง Dependencies
```bash
# ติดตั้ง PHP Dependencies แบบ Optimize สำหรับ Production
composer install --no-dev --optimize-autoloader

# ติดตั้ง Node.js Packages และทำการ Build Assets
npm ci
npm run build
```

### 2.3 ตั้งค่า Environment (.env)
ตรวจสอบและปรับแต่งค่าในไฟล์ `.env` สำหรับสภาพแวดล้อม Production:
```dotenv
APP_NAME=ITDeskService
APP_ENV=production
APP_KEY=base64:...
APP_DEBUG=false
APP_URL=https://itdeskservice-demo.com

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=itdeskservice_db
DB_USERNAME=itdeskservice_user
DB_PASSWORD=your_secure_password

# การตั้งค่าโซนเวลาไทย
APP_TIMEZONE=Asia/Bangkok
```

### 2.4 การจัดการสิทธิ์โฟลเดอร์และ Public Storage
```bash
# สร้าง Symlink สำหรับไฟล์แนบ
php artisan storage:link

# ตั้งค่าสิทธิ์โฟลเดอร์ storage และ bootstrap/cache
chmod -R 775 storage bootstrap/cache
```
> ห้ามใช้ `chmod -R 777` ไม่ว่ากรณีใด หากพบไฟล์ที่ทุกคนเขียนได้ ให้ใช้ `chmod o-w` ตามข้อ 3.3

### 2.5 Migration และ Caching
```bash
# รัน Database Migration
php artisan migrate --force

# ทำการ Cache คอนฟิกูเรชันและเส้นทางเพื่อประสิทธิภาพสูงสุด
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

---

## 3. การตั้งค่างานอัตโนมัติ (Cron Jobs & Scheduled Tasks)

ระบบ ITDeskService มีฟังก์ชันงานเบื้องหลังที่สำคัญอย่างยิ่ง เช่น การตรวจสอบ SLA ทุกนาที และการสำรองข้อมูลประจำวัน จึง**ต้องตั้งค่า Cron Job** บน CloudPanel ดังนี้:

### 3.1 เพิ่ม Crontab บน Server (ต้องมี 2 บรรทัด)
ล็อกอิน SSH ด้วยผู้ใช้ `itdeskservice` แล้วพิมพ์ `crontab -e` จากนั้นเพิ่ม 2 บรรทัดนี้ (ระวังอย่าเขียนทับบรรทัดเดิม):
```bash
* * * * * cd /home/itdeskservice-demo/htdocs/itdeskservice-demo.com && php artisan schedule:run >> /dev/null 2>&1
* * * * * cd /home/itdeskservice-demo/htdocs/itdeskservice-demo.com && php artisan queue:work database --queue=default --stop-when-empty --max-time=55 --tries=3 >> /dev/null 2>&1
```
- บรรทัดที่ 1 **Scheduler:** รันงานตามตารางในข้อ 3.2
- บรรทัดที่ 2 **Queue Worker:** ส่งอีเมลแจ้งเตือนที่อยู่ในคิว (`QUEUE_CONNECTION=database`) หากไม่มีบรรทัดนี้ อีเมลจะค้างอยู่ในตาราง `jobs` และไม่ถูกส่ง (`--stop-when-empty --max-time=55` ทำให้ worker จบเองทุกนาทีและใช้โค้ดใหม่หลัง `git pull` โดยไม่ต้อง restart)
- ตรวจสอบด้วย `crontab -l | grep -v "^#"` ต้องเห็นครบ 2 บรรทัด และหน้า **สถานะระบบ** หมวด "งานอัตโนมัติ" ต้องเป็นสีเขียวทั้งหมด

> ⚠️ **ห้ามล้างคิวที่ค้างนานแล้วเปิด worker ทันที:** หาก `jobs` ค้างมานาน (เช่นแจ้งเตือน SLA เก่า) ให้ล้างก่อนด้วย `php artisan queue:clear database --queue=default --force` มิฉะนั้นผู้รับจะได้อีเมลเก่าจำนวนมากพร้อมกัน

### 3.2 ตารางงานที่ระบบจะรันอัตโนมัติ (เวลาไทย Asia/Bangkok)

| งานที่รัน (Command) | ความถี่ (Interval) | หน้าที่และความสำคัญ |
| :--- | :---: | :--- |
| `scheduler_heartbeat` | **ทุก 1 นาที** | บันทึกเวลาล่าสุดที่ Scheduler ทำงาน ให้หน้าสถานะระบบตรวจได้ |
| `sla:check-warnings` | **ทุก 1 นาที** | ตรวจสอบเคสใกล้หมดเวลา SLA (Warning) และเคสเกินเวลา (Breached) แล้วส่งแจ้งเตือนผ่านคิว |
| `audit:purge` | **ทุกวัน (00:00 น.)** | ลบ Audit Log ที่เก่าเกินกำหนด |
| `backup:run --disable-notifications` | **ทุกวัน (00:00 น.)** | สำรองฐานข้อมูล ไฟล์แนบ และไฟล์โปรเจกต์ เป็นไฟล์ ZIP เข้ารหัส AES-256 |
| `backup:clean --disable-notifications` | **ทุกวัน (00:30 น.)** | ลบไฟล์สำรองข้อมูลที่เก่าเกินกำหนดตาม Retention Policy |

### 3.3 สิทธิ์โฟลเดอร์และผู้ใช้บน Server
- PHP-FPM (เว็บ) ทำงานในชื่อ site user `itdeskservice-demo` ส่วน SSH/Cron ใช้ `itdeskservice` ซึ่งอยู่กลุ่ม `itdeskservice-demo` เดียวกัน
- Disk `local` (`storage/app/private`) ตั้งค่าให้สร้างไฟล์ `0660` และโฟลเดอร์ `0770` (ใน `config/filesystems.php`) ทั้งสองผู้ใช้จึงอ่าน/เขียนไฟล์ของกันและกันได้
- โฟลเดอร์ไฟล์แนบที่สร้างไว้ก่อนการแก้ไขนี้ต้องปรับสิทธิ์ด้วยมือ: `chmod 2770 storage/app/private/attachments storage/app/private/comments` (ดูผลได้ที่แถว "โฟลเดอร์ไฟล์แนบ" ในหน้าสถานะระบบ)
- `storage` และ `bootstrap/cache` ต้องไม่มีไฟล์ที่ทุกคนเขียนได้ (`777`) เนื่องจากไฟล์มีเจ้าของ 2 คน และแต่ละคนเปลี่ยนสิทธิ์ได้เฉพาะไฟล์ของตน จึงต้องรัน 2 รอบ (ถอดเฉพาะสิทธิ์เขียนของผู้ใช้อื่น สิทธิ์เจ้าของและกลุ่มยังอยู่ครบ):
  ```bash
  # รอบที่ 1: ผู้ใช้ SSH itdeskservice
  find storage bootstrap/cache -user itdeskservice -perm -o+w \( -type f -o -type d \) -exec chmod o-w {} +
  # รอบที่ 2: Site User itdeskservice-demo (ssh itdeskservice-demo@192.168.7.122 ดูรหัสที่ CloudPanel → Site → Settings)
  find storage bootstrap/cache -user itdeskservice-demo -perm -o+w \( -type f -o -type d \) -exec chmod o-w {} +
  # ตรวจ: ต้องได้ 0
  find storage bootstrap/cache -perm -o+w | wc -l
  ```
  หากรันรอบที่ 2 ด้วย `itdeskservice` จะขึ้น `Operation not permitted` (ไม่มีอะไรเสียหาย) ให้ตรวจ prompt ว่าเป็น `itdeskservice-demo@webserver` ก่อน และใช้ Site User เฉพาะงานนี้ งานประจำ เช่น `git pull` ให้ใช้ `itdeskservice`

---

## 4. ขั้นตอนการอัปเดตระบบประจำวัน (Production Update Workflow)

เมื่อผู้พัฒนาทำการ Commit และ Push โค้ดขึ้น GitHub แล้ว ให้ล็อกอินเข้า SSH ของ CloudPanel และรันคำสั่งตามลำดับนี้:

```bash
# 1. ไปยังโฟลเดอร์โปรเจกต์
cd /home/itdeskservice-demo/htdocs/itdeskservice-demo.com

# 2. ป้องกัน Git Dubious Ownership และดึงโค้ดใหม่
git config --global --add safe.directory /home/itdeskservice-demo/htdocs/itdeskservice-demo.com
git pull

# 3. อัปเดต Dependencies (เฉพาะเมื่อ composer.lock เปลี่ยน)
#    ไม่ต้องรัน npm บน Server เพราะไฟล์ที่ build แล้วใน public/build ถูก commit มาด้วย
composer install --no-dev --optimize-autoloader

# 4. อัปเดตโครงสร้างฐานข้อมูล (ถ้ามี Migration ใหม่)
php artisan migrate --force

# 5. เคลียร์และสร้าง Cache ใหม่
php artisan optimize:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

---

## 5. การสำรองข้อมูลและการกู้คืน (Backup & Disaster Recovery)

### 5.1 ตำแหน่งจัดเก็บและการเข้ารหัส
ไฟล์ ZIP สำรองข้อมูลถูกสร้างไว้ที่ (โฟลเดอร์ตั้งชื่อตาม `APP_NAME`):
```text
storage/app/private/ITDeskService/
```
- ไฟล์ถูกเข้ารหัส AES-256 ด้วย `BACKUP_ARCHIVE_PASSWORD` ใน `.env` (ตั้งเมื่อ 1 ธันวาคม 2026) **ต้องจดรหัสนี้เก็บไว้นอก Server** (Password Manager หรือซองปิดผนึก) หากไม่มีรหัสจะเปิดไฟล์ Backup ไม่ได้
- รหัสห้ามมีช่องว่างและ `' " $ # \` (ปัจจุบันใช้รหัส 10 ตัวตามที่ผู้ดูแลกำหนด) ให้เพิ่มด้วยคำสั่งที่ไม่แสดงรหัสบนจอ:
  ```bash
  read -rsp "รหัส Backup: " P; echo; printf "BACKUP_ARCHIVE_PASSWORD='%s'\n" "$P" >> .env; unset P; php artisan config:clear
  ```
  > ⚠️ ห้ามแก้ `.env` แล้วปล่อยให้รูปแบบผิด (เช่นไม่มี `=`) เพราะ Laravel จะอ่าน `.env` ไม่ได้และเว็บจะล่มทั้งระบบ ให้ `cp .env .env.bak-$(date +%F)` ก่อนแก้ทุกครั้ง และลบไฟล์สำรองเมื่อใช้งานได้แล้ว
- ผู้ดูแลระบบดาวน์โหลดไฟล์ ZIP ได้จากเมนู Backup บนเว็บ

### 5.2 สำเนานอก Server (Off-site Copy)
- โน้ตบุ๊กผู้ดูแลระบบดึงไฟล์ Backup ล่าสุดทุกวันด้วย Task Scheduler `ITDeskService Backup Pull` (09:00 น. และทุกครั้งที่ล็อกอิน, ตามดึงย้อนหลังหากเครื่องปิด) ผ่าน `scp` ด้วย SSH Key เฉพาะ `~/.ssh/itdesk_backup`
- **Public Key ต้องเพิ่มผ่าน CloudPanel** (Site → SSH/FTP → SSH User `itdeskservice` → SSH Keys) ห้ามเพิ่มด้วยมือใน `~/.ssh/authorized_keys` เพราะ CloudPanel เขียนทับไฟล์นี้ได้ (เคยหายไปแล้วครั้งหนึ่ง ทำให้ขึ้น `Permission denied (publickey,password)`)
- ตรวจว่ารหัสที่จดไว้เปิดไฟล์ล่าสุดได้ด้วย `%USERPROFILE%\ITDeskBackup\check-backup-password.ps1` (แตกเฉพาะ SQL dump ไปโฟลเดอร์ชั่วคราวแล้วลบทันที)
- สคริปต์ `%USERPROFILE%\ITDeskBackup\pull-backup.ps1` ตรวจขนาดไฟล์เทียบกับ Server, ดึงเฉพาะไฟล์ที่เข้ารหัสแล้ว, เก็บ 60 วัน และบันทึกผลใน `pull-backup.log`
- ต้องต่อเครือข่ายบริษัทที่เข้าถึงพอร์ต 22 ของ Server ได้ และควรย้ายไปเครื่องที่เปิดตลอด (File Server/NAS) ในอนาคต

### 5.3 การกู้คืน (Restore) และการทดสอบ
แนะนำให้ทำผ่าน Command Line เพื่อป้องกัน Web Timeout และ**ทดสอบ Restore บนเครื่องอื่นทุก 3 เดือน**:

1. แตกไฟล์ด้วยรหัส Backup (`unzip` บน Linux เปิด AES-256 ไม่ได้ ให้ใช้ 7-Zip หรือ PHP `ZipArchive::setPassword()`)
2. สร้างฐานข้อมูลเปล่า `utf8mb4` แล้วนำเข้า `db-dumps/mysql-itdeskservice.sql`
3. คัดลอก `storage/app/private/attachments` และ `comments` กลับไปที่โปรเจกต์
4. ตรวจจำนวนใบงาน/ผู้ใช้, เปิดไฟล์แนบ, ภาษาไทย และ `php artisan migrate:status` ต้องไม่มี Pending
5. ลบฐานข้อมูลทดสอบและไฟล์ที่แตกออก (มี `.env` ของ Production)

ผลทดสอบครั้งแรก (1 ธันวาคม 2026): ไฟล์ `2026-12-01-16-59-35.zip` กู้คืนสำเร็จใน 202 วินาที ข้อมูลและไฟล์แนบครบ (สคริปต์ `%USERPROFILE%\ITDeskBackup
estore-test.ps1`)

---

## 6. การแก้ปัญหาที่พบบ่อย (Troubleshooting & FAQs)

### ปัญหาที่ 1: Git Error `fatal: detected dubious ownership in repository`
- **สาเหตุ:** สิทธิ์ของโฟลเดอร์เป็นของผู้ใช้งานอื่นหรือระบบความปลอดภัยของ Git
- **วิธีแก้:** รันคำสั่งระบุไดเรกทอรีที่ปลอดภัย:
  ```bash
  git config --global --add safe.directory /home/itdeskservice-demo/htdocs/itdeskservice-demo.com
  ```

### ปัญหาที่ 2: อัปโหลดรูปภาพหลักฐานไม่ผ่าน (HTTP 413 Payload Too Large)
- **สาเหตุ:** ค่าขนาดอัปโหลดใน NGINX ต่ำกว่าขนาดไฟล์ (ระบบอนุญาตไฟล์รูปสูงสุด 5MB)
- **วิธีแก้:** เพิ่มค่าใน NGINX Configuration บน CloudPanel:
  ```nginx
  client_max_body_size 10M;
  ```
  และใน `php.ini`:
  ```ini
  upload_max_filesize = 10M
  post_max_size = 12M
  ```

### ปัญหาที่ 3: ระบบไม่ส่งแจ้งเตือน SLA ทางอีเมล
- **สาเหตุ:** การตั้งค่า SMTP ในหน้า Settings ผิดพลาด หรือ Crontab ไม่ได้ทำงาน
- **วิธีแก้:**
  1. เข้าหน้าเมนู **ตั้งค่าระบบ (Settings)** ในฐานะ Administrator แล้วกดปุ่ม **"ตรวจสอบการตั้งค่า (Test Connection)"** เพื่อส่งอีเมลทดสอบ
  2. ตรวจสอบว่า Crontab มีครบทั้ง `schedule:run` และ `queue:work` (ข้อ 3.1) และหน้าสถานะระบบแถว "งานค้างในคิว" ต้องเป็น 0
  3. ดูงานที่ส่งไม่สำเร็จด้วย `php artisan queue:failed` และประวัติ Error ในไฟล์ `storage/logs/laravel.log`

### ปัญหาที่ 4: `ssh: connect to host ... port 22: Connection timed out`
- **สาเหตุ:** เครื่องอยู่คนละเครือข่าย/VLAN กับ Server หรือ Firewall อนุญาตพอร์ต 22 เฉพาะบางเครือข่าย (เว็บพอร์ต 443 ยังเข้าได้ตามปกติ)
- **วิธีแก้:** ต่อเครือข่ายเดียวกับที่ใช้ SSH ได้ หรือเพิ่มช่วง IP ของเครื่องใน CloudPanel → Admin Area → Security → Firewall (พอร์ต 22)

### ปัญหาที่ 5: เปิดหรืออัปโหลดไฟล์แนบไม่ได้หลังรันคำสั่งผ่าน SSH
- **สาเหตุ:** โฟลเดอร์ใน `storage/app/private` ถูกสร้างโดยผู้ใช้ SSH ด้วยสิทธิ์ `700` ทำให้ PHP-FPM เข้าไม่ได้
- **วิธีแก้:** `chmod 2770 storage/app/private/attachments storage/app/private/comments` (ดูข้อ 3.3)
