SELECT s.id, s.employee_id, e.employee_number AS binding_number,
       s.work_date, s.starts_at_utc, s.ends_at_utc, s.timezone,
       s.grace_minutes, s.absent_after_minutes,
       COALESCE(
         (SELECT c.corrected_at_utc FROM hr_attendance_corrections c
          WHERE c.organization_id = s.organization_id AND c.shift_id = s.id
            AND c.action = 'check_in' AND c.status = 'approved' ORDER BY c.id DESC LIMIT 1),
         pin.occurred_at_utc) AS check_in,
       COALESCE(
         (SELECT c.corrected_at_utc FROM hr_attendance_corrections c
          WHERE c.organization_id = s.organization_id AND c.shift_id = s.id
            AND c.action = 'check_out' AND c.status = 'approved' ORDER BY c.id DESC LIMIT 1),
         pout.occurred_at_utc) AS check_out,
       EXISTS (SELECT 1 FROM hr_attendance_corrections c
               WHERE c.organization_id = s.organization_id AND c.shift_id = s.id
                 AND c.status = 'approved' AND c.action IN ('check_in','check_out')) AS corrected,
       (EXISTS (SELECT 1 FROM hr_attendance_corrections c
                WHERE c.organization_id = s.organization_id AND c.shift_id = s.id AND c.status = 'requested')
         OR EXISTS (SELECT 1 FROM hr_field_duty_requests d
                    WHERE d.organization_id = s.organization_id AND d.shift_id = s.id AND d.status = 'requested')
         OR EXISTS (SELECT 1 FROM hr_leave_requests l
                    WHERE l.organization_id = s.organization_id AND l.employee_id = s.employee_id
                      AND s.work_date BETWEEN l.starts_on AND l.ends_on AND l.status = 'requested')) AS review_pending,
       EXISTS (SELECT 1 FROM hr_field_duty_requests d
               WHERE d.organization_id = s.organization_id AND d.shift_id = s.id AND d.status = 'approved') AS field_duty,
       EXISTS (SELECT 1 FROM hr_leave_requests l
               WHERE l.organization_id = s.organization_id AND l.employee_id = s.employee_id
                 AND s.work_date BETWEEN l.starts_on AND l.ends_on AND l.status = 'approved') AS on_leave
FROM hr_shift_assignments s
JOIN hr_organizations o ON o.id = s.organization_id AND o.status = 'active' AND o.timezone = 'Asia/Karachi'
JOIN hr_employees e ON e.organization_id = s.organization_id AND e.id = s.employee_id AND e.status = 'active' AND (e.joined_on IS NULL OR e.joined_on <= s.work_date)
LEFT JOIN hr_attendance_punches pin ON pin.organization_id = s.organization_id AND pin.shift_id = s.id AND pin.action = 'check_in'
LEFT JOIN hr_attendance_punches pout ON pout.organization_id = s.organization_id AND pout.shift_id = s.id AND pout.action = 'check_out'
WHERE s.organization_id = ? AND s.work_date = ?
  AND (o.linked_company_id = ? OR (o.linked_company_id IS NULL AND ? IS NULL))
  AND s.employee_id IN (/*ids*/)
ORDER BY s.id
