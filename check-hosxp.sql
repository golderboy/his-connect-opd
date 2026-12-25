-- HOSxP XE | เลือกรันทีละข้อ เปลี่ยนวันที่ ค.ศ. ให้ตรงกับวันที่ตรวจสอบ ใช้บัญชีอ่านอย่างเดียว
-- ยอดก่อนกรอง OPD/ER ห้ามส่งต่อผลที่มีชื่อบัญชี ข้อ 09
-- 01 แผนกและจุดบริการ
-- ค้นชื่อห้องยา การเงิน กลับบ้าน LAB เอกซเรย์ และ ER ในผลลัพธ์ จด depcode ตามจริง รวมศูนย์นำหน้า ใช้รายชื่อนี้ตรวจรหัสทุกห้องก่อนกำหนดค่า
SELECT depcode, department, roomno
FROM kskdepartment ORDER BY depcode;

-- 02 แผนกหลักที่มีผู้มารับบริการ
-- ดูจำนวนก่อนกรองเพื่อเลือก exclude_deps ตรวจรหัสที่ชื่อว่างกับผู้ดูแลระบบ
SELECT o.main_dep, k.department, COUNT(DISTINCT o.vn) AS visits
FROM ovst o LEFT JOIN kskdepartment k ON k.depcode=o.main_dep
WHERE o.vstdate='2000-01-01'
GROUP BY o.main_dep,k.department ORDER BY visits DESC;

-- 03 ประเภทการมา
-- เลือก exclude_ovstist จากชื่อที่โรงพยาบาลใช้จริง ค่า visits เป็นศูนย์ได้ เพราะแสดงทะเบียนทุกประเภท
SELECT i.ovstist,i.name,COUNT(DISTINCT o.vn) AS visits
FROM ovstist i LEFT JOIN ovst o
  ON o.ovstist=i.ovstist AND o.vstdate='2000-01-01'
GROUP BY i.ovstist,i.name ORDER BY i.ovstist;

-- 04 ห้องยาและการเงินจากเวลาบริการ
-- ตรวจจุดที่มี OPD-RX-ENTRY และ OPD-FINANCE หากห้องยามีหลายจุด ให้พิจารณาคง drug_dep ว่างเพื่อรักษารหัสเดิม
SELECT s.ovst_service_time_type_code AS service_code,
       s.depcode,k.department,COUNT(DISTINCT o.vn) AS visits
FROM ovst o JOIN ovst_service_time s ON s.vn=o.vn
LEFT JOIN kskdepartment k ON k.depcode=s.depcode
WHERE o.vstdate='2000-01-01'
  AND s.ovst_service_time_type_code IN ('OPD-RX-ENTRY','OPD-FINANCE')
GROUP BY s.ovst_service_time_type_code,s.depcode,k.department
ORDER BY visits DESC;

-- 05 เส้นทางคิวไปจุดกลับบ้าน
-- หาปลายทางกลับบ้านเพื่อกำหนด home_queue และ home_name แล้วดูต้นทางห้องยาและการเงินสำหรับ drug_queue กับ cash_queue ยืนยันกับเจ้าหน้าที่ก่อนใช้ จำนวนนี้ยังไม่ผ่านเงื่อนไขคิวคู่เดียว
SELECT q.from_depcode AS from_code,a.department AS from_name,
       q.depcode AS to_code,b.department AS to_name,
       COUNT(DISTINCT o.vn) AS visits
FROM ovst o JOIN opd_dep_queue q ON q.vn=o.vn
LEFT JOIN kskdepartment a ON a.depcode=q.from_depcode
LEFT JOIN kskdepartment b ON b.depcode=q.depcode
WHERE o.vstdate='2000-01-01'
GROUP BY q.from_depcode,a.department,q.depcode,b.department
ORDER BY visits DESC;

-- 06 ห้อง LAB
-- เทียบชื่อห้องกับข้อ 01 เพื่อเลือก lab_dep รหัส lab_room_id ใช้ภายในระบบ LAB ถ้าชื่อว่างให้ตรวจทะเบียนห้องและวันอื่น
SELECT l.lab_room_id,r.lab_room_name,COUNT(*) AS lab_orders
FROM ovst o JOIN lab_head l ON l.vn=o.vn
LEFT JOIN lab_room r ON r.lab_room_id=l.lab_room_id
WHERE o.vstdate='2000-01-01'
GROUP BY l.lab_room_id,r.lab_room_name ORDER BY lab_orders DESC;

-- 07 ห้อง X-ray
-- ตรวจรหัสที่พบเทียบทะเบียนข้อ 08 และตรวจชื่อห้องกับข้อ 01 ก่อนเลือก xray_dep ถ้าไม่มีรายการให้ลองวันอื่น
SELECT x.xray_room_id,COUNT(*) AS reports
FROM ovst o JOIN xray_report x ON x.vn=o.vn
WHERE o.vstdate='2000-01-01'
GROUP BY x.xray_room_id ORDER BY reports DESC;

-- 08 ทะเบียนห้อง X-ray
-- ให้ผู้ดูแลรังสียืนยันความสัมพันธ์ของ xray_room กับ xray_room_id ในรุ่นที่ใช้ ห้ามนำเลขห้องมาแทน depcode โดยอัตโนมัติ
SELECT xray_room,name FROM xray_room ORDER BY xray_room;

-- 09 ค้นหาบัญชีลงทะเบียนผ่าน Kiosk
-- ตรวจบนเครื่องภายในเท่านั้น ผลมีชื่อบัญชีบุคลากร ห้ามแนบผลไปกับคู่มือ ยืนยันบัญชีตู้กับเจ้าหน้าที่ก่อนเลือกคำค้น
SELECT o.staff,COUNT(DISTINCT o.vn) AS visits
FROM ovst o WHERE o.vstdate='2000-01-01'
GROUP BY o.staff ORDER BY visits DESC;

-- 10 ทดสอบการจำแนก Kiosk
-- เปลี่ยน smartq ให้ตรงกับ kiosk_regex แล้วเทียบจำนวนกับทะเบียนตู้ในวันเดียวกัน ค่านี้กำหนด register_type เท่านั้น
WITH cfg AS (SELECT 'smartq' AS kiosk_regex)
SELECT CASE WHEN c.kiosk_regex<>''
        AND o.staff REGEXP c.kiosk_regex THEN '2' ELSE '1' END AS register_type,
       COUNT(DISTINCT o.vn) AS visits
FROM ovst o CROSS JOIN cfg c WHERE o.vstdate='2000-01-01'
GROUP BY 1;
