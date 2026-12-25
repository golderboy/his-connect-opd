visits AS (
    SELECT v.vn, v.vstdate, v.ovstist, v.ovstost, v.main_dep, v.visit_type,
           CASE WHEN p.kiosk_regex<>'' AND v.staff REGEXP p.kiosk_regex THEN '2' ELSE '1' END AS register_type,
           TIMESTAMP(v.vstdate, v.vsttime) AS registered,
           NULLIF(TRIM(h.hospitalcode), '') AS hospcode
    FROM ovst v
    JOIN params p ON p.visit_day = v.vstdate
    CROSS JOIN (SELECT hospitalcode FROM opdconfig LIMIT 1) h
    WHERE NULLIF(TRIM(v.an), '') IS NULL
      AND NOT EXISTS (SELECT 1 FROM ipt i WHERE i.vn = v.vn)
      AND NOT EXISTS (SELECT 1 FROM ovstost o
                      WHERE o.ovstost = v.ovstost AND o.export_code = '2')
      AND NOT EXISTS (SELECT 1 FROM ovst_cancel c WHERE c.vn=v.vn)
      AND COALESCE(v.ovstost,'') <> p.cancel_code
      AND NOT EXISTS (SELECT 1 FROM referout r WHERE r.vn=v.vn
                      AND COALESCE(r.cancel_status,'') <> 'Y' AND r.cancel_datetime IS NULL)
      AND NULLIF(TRIM(v.main_dep),'') IS NOT NULL
      AND FIND_IN_SET(TRIM(LEADING '0' FROM TRIM(v.main_dep)),p.exclude_deps)=0
      -- Exclude home visits and outreach. Keep other ambulatory services for review.
      AND FIND_IN_SET(COALESCE(v.ovstist,''),p.exclude_ovstist)=0
),
emergency AS (
    SELECT e.vn, MAX(e.er_emergency_level_id) AS triage,
           MAX(COALESCE(e.leave_datetime, e.finish_time)) AS er_end
    FROM visits v JOIN er_regist e ON e.vn = v.vn
    GROUP BY e.vn
),
appointments AS (
    SELECT a.visit_vn AS vn, MIN(TIMESTAMP(a.nextdate, a.nexttime)) AS appt
    FROM visits v JOIN oapp a ON a.visit_vn = v.vn AND a.nextdate = v.vstdate
    GROUP BY a.visit_vn
),
service AS (
    SELECT s.vn, MAX(s.service_end_datetime) AS last_end
    FROM visits v JOIN ovst_service_time s ON s.vn = v.vn
    WHERE s.ovst_service_time_type_code IN
          ('OPD-DOCTOR','OPD-DENTAL','OPD-ER','OPD-FINANCE','OPD-RX-ENTRY')
      AND s.service_end_datetime >= v.registered
      AND (s.service_begin_datetime IS NULL OR s.service_end_datetime >= s.service_begin_datetime)
    GROUP BY s.vn
),
-- Only use a single unambiguous queue pair. This measures queue entry
-- to transfer home, not the exact moment of dispensing/payment.
queue_pairs AS (
    SELECT v.vn, q.depcode AS dep, MIN(q.queue_datetime) AS time_start,
           MAX(h.queue_datetime) AS time_end
    FROM visits v
    CROSS JOIN params p
    JOIN opd_dep_queue q ON q.vn=v.vn AND q.depcode<>'' AND q.depcode IN (p.drug_queue,p.cash_queue)
    JOIN opd_dep_queue h ON h.vn=q.vn AND h.from_depcode=q.depcode AND h.depcode=p.home_queue AND h.depcode<>''
    WHERE q.queue_datetime >= v.registered AND h.queue_datetime >= q.queue_datetime
    GROUP BY v.vn,q.depcode
    HAVING COUNT(*)=1
),
receipts AS (
    SELECT DISTINCT p.vn, COALESCE(p.bill_date_time,TIMESTAMP(p.bill_date,p.bill_time)) AS paid
    FROM visits v JOIN rcpt_print p ON p.vn=v.vn
    WHERE NOT EXISTS (SELECT 1 FROM rcpt_abort a WHERE a.rcpno=p.rcpno)
      AND COALESCE(p.bill_date_time,TIMESTAMP(p.bill_date,p.bill_time)) >= v.registered
),
supplement AS (
    SELECT q.vn, IF(q.dep=p.drug_queue,'DRUG','CASH') AS stage_code,q.dep,q.time_start,q.time_end
    FROM queue_pairs q CROSS JOIN params p
    WHERE NOT EXISTS (SELECT 1 FROM ovst_service_time f JOIN visits b ON b.vn=f.vn
        WHERE f.vn=q.vn AND f.ovst_service_time_type_code=IF(q.dep=p.drug_queue,'OPD-RX-ENTRY','OPD-FINANCE')
          AND f.service_begin_datetime >= b.registered AND f.service_end_datetime >= f.service_begin_datetime)
    UNION ALL
    SELECT r.vn,'CASH',NULL,r.paid,r.paid
    FROM receipts r
    WHERE NOT EXISTS (SELECT 1 FROM ovst_service_time f JOIN visits b ON b.vn=f.vn
        WHERE f.vn=r.vn AND f.ovst_service_time_type_code='OPD-FINANCE'
          AND f.service_begin_datetime >= b.registered AND f.service_end_datetime >= f.service_begin_datetime)
),
extra_end AS (
    SELECT vn,MAX(time_end) AS last_end FROM supplement GROUP BY vn
),
visit_rows AS (
SELECT CONCAT(v.hospcode, '-', v.vn) AS visit_id,
       v.hospcode, v.vn, v.vstdate AS visit_date,
       NULL AS prescription_no,
       CASE WHEN e.triage BETWEEN 1 AND 5 THEN CAST(e.triage AS CHAR) ELSE 'N' END AS triage_level,
       CASE WHEN (p.tele_type<>'' AND v.ovstist=p.tele_type) OR (p.tele_dep<>'' AND v.main_dep=p.tele_dep) THEN '5'
            WHEN FIND_IN_SET(v.ovstist,p.appointment_types)>0 OR a.appt IS NOT NULL THEN '2'
            WHEN p.other_type<>'' AND v.ovstist=p.other_type THEN '99' ELSE '1' END AS service_type,
       v.register_type,
       NULL AS clinic,
       NULLIF(TRIM(v.main_dep),'') AS clinic_code,
       CASE WHEN e.vn IS NOT NULL OR FIND_IN_SET(v.main_dep,p.er_deps)>0 OR v.ovstost = p.er_code THEN 'E'
            WHEN v.visit_type IN ('O','Y') OR FIND_IN_SET(v.main_dep,p.other_deps)>0 THEN 'O'
            ELSE 'G' END AS clinic_type,
       a.appt AS time_appointment,
       NULL AS time_arrival,
       v.registered AS time_regis,
       -- Extend the original end only with evidence from fallback events.
       COALESCE(GREATEST(COALESCE(x.last_end,v.registered),
       -- Preserve the previous service/ER end. Only for completed visits (99),
       -- fall back to the last transfer to the local "home" queue (999).
       -- Queue time is a proxy, not a measured departure or billing time.
       CASE WHEN e.er_end >= v.registered AND (s.last_end IS NULL OR e.er_end > s.last_end)
            THEN e.er_end
            WHEN s.last_end IS NOT NULL THEN s.last_end
            WHEN v.ovstost = p.finish_code THEN (
                SELECT MAX(q.queue_datetime)
                FROM opd_dep_queue q
                JOIN kskdepartment k ON k.depcode = q.depcode
                WHERE q.vn = v.vn AND q.depcode = p.home_queue AND q.depcode<>''
                  AND CONVERT(k.department USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(p.home_name USING utf8mb4) COLLATE utf8mb4_unicode_ci
                  AND q.queue_datetime >= v.registered
            )
       END), x.last_end) AS time_finished,
       CASE v.ovstost WHEN p.finish_code THEN '1'
            WHEN p.result4 THEN '4' WHEN p.result5 THEN '5' WHEN p.result6 THEN '6'
            WHEN p.result7 THEN '7' WHEN p.result8 THEN '8' ELSE 'N' END AS result_code,
       NULL AS detail,
       'HOSxP' AS data_source
FROM visits v CROSS JOIN params p
LEFT JOIN emergency e ON e.vn = v.vn
LEFT JOIN appointments a ON a.vn = v.vn
LEFT JOIN service s ON s.vn = v.vn
LEFT JOIN extra_end x ON x.vn=v.vn
),
eligible AS (
    SELECT * FROM visit_rows
    WHERE time_finished BETWEEN time_regis + INTERVAL (SELECT min_minutes FROM params) MINUTE
                            AND time_regis + INTERVAL (SELECT max_minutes FROM params) MINUTE
),
day_vn AS (
    SELECT vn,registered,registered + INTERVAL (SELECT max_minutes FROM params) MINUTE AS time_finished FROM visits
),
events AS (
    SELECT s.vn,
           CASE s.ovst_service_time_type_code
             WHEN 'OPD-SCREEN' THEN 'SCR'
             WHEN 'OPD-RX-ENTRY' THEN 'DRUG'
             WHEN 'OPD-FINANCE' THEN 'CASH'
             ELSE 'PE' END AS stage_code,
           NULLIF(TRIM(s.depcode),'') AS dep,
           CASE WHEN NULLIF(TRIM(d.licenseno),'') IS NOT NULL THEN
             CASE LEFT(d.provider_type_code,2)
               WHEN '01' THEN 'DR' WHEN '02' THEN 'DENT'
               WHEN '03' THEN 'NURSE' ELSE 'LIC' END END AS reference_type,
           CONVERT(NULLIF(TRIM(d.licenseno),'') USING utf8mb4) COLLATE utf8mb4_unicode_ci AS reference_code,
           s.service_begin_datetime AS time_start, s.service_end_datetime AS time_end
    FROM day_vn b JOIN ovst_service_time s ON s.vn=b.vn
    LEFT JOIN doctor d ON d.code=s.doctor
      AND s.ovst_service_time_type_code IN ('OPD-DOCTOR','OPD-DENTAL','OPD-ER')
    WHERE s.ovst_service_time_type_code IN
          ('OPD-SCREEN','OPD-DOCTOR','OPD-DENTAL','OPD-ER','OPD-RX-ENTRY','OPD-FINANCE')
    UNION ALL
    -- Fallback for days without a recorded service interval.
    SELECT DISTINCT d.vn,'PE',NULLIF(TRIM(d.depcode),''),NULL,NULL,d.begin_time,d.end_time
    FROM day_vn b JOIN dtmain d ON d.vn=b.vn
    WHERE NOT EXISTS (SELECT 1 FROM ovst_service_time f WHERE f.vn=d.vn
        AND f.ovst_service_time_type_code='OPD-DENTAL'
        AND f.service_begin_datetime >= b.registered
        AND f.service_end_datetime BETWEEN f.service_begin_datetime AND b.time_finished)
    UNION ALL
    SELECT e.vn,'PE',NULL,NULL,NULL,e.doctor_tx_time,e.finish_time
    FROM day_vn b JOIN er_regist e ON e.vn=b.vn
    WHERE NOT EXISTS (SELECT 1 FROM ovst_service_time f WHERE f.vn=e.vn
        AND f.ovst_service_time_type_code IN ('OPD-ER','OPD-DOCTOR')
        AND f.service_begin_datetime >= b.registered
        AND f.service_end_datetime BETWEEN f.service_begin_datetime AND b.time_finished)
    UNION ALL
    SELECT l.vn,'LAB',NULL,'ORDNO',CAST(l.lab_order_number AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci,
           TIMESTAMP(l.order_date,l.order_time),TIMESTAMP(l.report_date,l.report_time)
    FROM day_vn b JOIN lab_head l ON l.vn=b.vn
    UNION ALL
    SELECT x.vn,'XRAY',NULL,'ORDNO',CAST(x.xn AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci,
           COALESCE(TIMESTAMP(x.request_date,x.request_time),TIMESTAMP(x.examined_date,x.examined_time)),
           TIMESTAMP(x.report_date,x.report_time)
    FROM day_vn b JOIN xray_report x ON x.vn=b.vn
    UNION ALL
    -- Retain the local EKG mapping from Query.txt.
    SELECT k.vn,'XRAY',NULL,'ORDNO',CAST(k.ekg_request_id AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci,
           TIMESTAMP(k.ekg_request_date,k.ekg_request_time),
           TIMESTAMP(k.ekg_report_date,k.ekg_report_time)
    FROM day_vn b JOIN ekg_request k ON k.vn=b.vn CROSS JOIN params p WHERE p.include_ekg=1
    UNION ALL
    SELECT c.vn,'CONS',NULL,NULL,NULL,
           TIMESTAMP(c.consult_date,c.consult_time),TIMESTAMP(c.reply_date,c.reply_time)
    FROM day_vn b JOIN doctor_consult c ON c.vn=b.vn
    UNION ALL
    SELECT c.vn,'CONS',NULL,NULL,NULL,c.ask_datetime,c.answer_datetime
    FROM day_vn b JOIN refer_consult c ON c.vn=b.vn
    UNION ALL
    SELECT s.vn,s.stage_code,s.dep,NULL,NULL,s.time_start,s.time_end
    FROM supplement s CROSS JOIN params p
    WHERE s.dep IS NOT NULL OR NOT EXISTS
        (SELECT 1 FROM queue_pairs q WHERE q.vn=s.vn AND q.dep=p.cash_queue)
),
mapped_events AS (
    SELECT e.vn,e.stage_code,e.reference_type,e.reference_code,e.time_start,e.time_end,
           COALESCE(NULLIF(TRIM(CASE e.stage_code
               WHEN 'DRUG' THEN p.drug_dep WHEN 'LAB' THEN p.lab_dep
               WHEN 'XRAY' THEN p.xray_dep END),''),e.dep) AS dep
    FROM events e CROSS JOIN params p
),
valid_events AS (
SELECT v.visit_id, v.vn, t.stage_code,
       CASE WHEN CHAR_LENGTH(t.reference_code) BETWEEN 1 AND 20 THEN t.reference_type END AS reference_type,
       CASE WHEN CHAR_LENGTH(t.reference_code) BETWEEN 1 AND 20 THEN t.reference_code END AS reference_code,
       COALESCE(t.dep,v.clinic_code) AS clinic_code,
       CASE WHEN FIND_IN_SET(t.dep,p.er_deps)>0 THEN 'E'
            WHEN FIND_IN_SET(t.dep,p.other_deps)>0 THEN 'O'
            ELSE v.clinic_type END AS clinic_type,
       t.time_start, t.time_end, NULL AS detail
FROM eligible v JOIN mapped_events t ON t.vn=v.vn CROSS JOIN params p
WHERE t.time_start >= v.time_regis AND t.time_end >= t.time_start
  AND t.time_end <= v.time_finished
  AND (t.dep IS NULL OR FIND_IN_SET(TRIM(LEADING '0' FROM t.dep),p.exclude_deps)=0)
)
