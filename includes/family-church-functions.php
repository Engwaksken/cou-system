<?php
declare(strict_types=1);

/**
 * "My Family & Church" for the member pages and the app: the member's own children in the church registers,
 * and the church's zones, departments and unions. Used by member/children.php, member/church.php and api/member.
 */
require_once __DIR__ . '/../member/_helpers.php';
require_once __DIR__ . '/access.php';

const FAMILY_SECTIONS = ['baptism' => 'Baptism Register', 'sunday' => 'Sunday School', 'youth' => 'Youth Registry'];

/** Church sections this member can open. A union is listed only for its active members. */
function fc_church_sections(mysqli $conn, int $memberId): array
{
    $sections = ['zones' => 'Church Zones', 'departments' => 'Departments'];
    if (member_union_status($conn, 'fathers_union', $memberId)) $sections['fathers'] = 'Fathers Union';
    if (member_union_status($conn, 'mothers_union', $memberId)) $sections['mothers'] = 'Mothers Union';
    return $sections;
}

/** Rows of one section: only children linked to this member, and only this member's departments and union record. */
function fc_rows(mysqli $conn, string $section, int $memberId): array
{
    switch ($section) {
        case 'baptism':
            return fc_baptisms($conn, $memberId);
        case 'sunday':
            if (!mp_table($conn, 'sunday_school_pupils')) return [];
            return mp_rows($conn, 'SELECT p.pupil_no,p.full_name pupil_name,c.class_name,p.parent_guardian,p.status FROM sunday_school_pupils p LEFT JOIN sunday_school_classes c ON c.id=p.class_id WHERE p.parent_member_id=? ORDER BY p.full_name', 'i', [$memberId]);
        case 'youth':
            if (!mp_table($conn, 'youth')) return [];
            $where = mp_has_col($conn, 'youth', 'guardian_member_id') ? 'y.guardian_member_id=?' : 'y.member_id=?';
            return mp_rows($conn, "SELECT y.youth_no,m.full_name youth_name,y.status FROM youth y LEFT JOIN members m ON m.id=y.member_id WHERE $where ORDER BY youth_name", 'i', [$memberId]);
        case 'zones':
            if (!mp_table($conn, 'church_zones')) return [];
            return mp_rows($conn, 'SELECT zone_name,zone_code,location,meeting_place,meeting_day,meeting_time,status FROM church_zones ORDER BY zone_name');
        case 'departments':
            if (!mp_table($conn, 'departments') || !mp_table($conn, 'department_members')) return [];
            return mp_rows($conn, "SELECT d.name,d.description,d.status FROM departments d JOIN department_members dm ON dm.dept_id=d.id JOIN members m ON m.id=dm.member_id WHERE dm.member_id=? AND COALESCE(m.status,'Active')='Active' AND COALESCE(d.status,'Active')='Active' ORDER BY d.name", 'i', [$memberId]);
        case 'fathers':
        case 'mothers':
            [$table, $number] = $section === 'fathers' ? ['fathers_union', 'fu_no'] : ['mothers_union', 'mu_no'];
            if (!member_union_status($conn, $table, $memberId)) return [];
            $joined = mp_has_col($conn, $table, 'date_joined') ? 'date_joined' : 'join_date';
            return mp_rows($conn, "SELECT $number,$joined AS join_date,status FROM $table WHERE member_id=?", 'i', [$memberId]);
    }
    return [];
}

/** Baptisms of the member's children, each with its fee, balance and whether the certificate can be collected. */
function fc_baptisms(mysqli $conn, int $memberId): array
{
    if (!mp_table($conn, 'baptisms')) return [];
    require_once __DIR__ . '/baptism-payment.php';
    bap_payment_ensure_columns($conn);
    $cols = mp_cols($conn, 'baptisms');
    $where = in_array('guardian_member_id', $cols, true) ? 'b.guardian_member_id=?' : 'b.member_id=?';
    $statusCol = in_array('status', $cols, true) ? ',b.status' : '';
    $rows = [];
    foreach (mp_rows($conn, "SELECT b.baptism_no,b.candidate_name,b.baptism_type,b.baptism_date{$statusCol},b.fee_amount,b.amount_paid,b.fee_waived FROM baptisms b WHERE $where ORDER BY b.baptism_date DESC", 'i', [$memberId]) as $r) {
        $status = bap_payment_status($r);
        $r['payment_status'] = ['Paid' => 'Paid', 'Partial' => 'Partly paid', 'Unpaid' => 'Not paid', 'Waived' => 'Fee waived', 'No Fee' => 'No fee'][$status] ?? $status;
        $r['balance'] = bap_payment_balance($r);
        $r['certificate'] = bap_payment_allows_certificate($r) ? 'Available from the church office' : 'Locked until the fee is paid';
        if ($status === 'Waived' || $status === 'No Fee') $r['fee_amount'] = $r['amount_paid'] = null;
        unset($r['fee_waived']);
        $rows[] = $r;
    }
    return $rows;
}
