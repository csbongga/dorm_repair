<?php
require_once 'includes/auth_check.php';
require_once '../connect.php';

$page_title = 'ตรวจสอบค่าน้ำ';
$current_page  = 'meter_verify';

// ====================================================================
// POST: verify / reject
// ====================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action   = $_POST['action']   ?? '';
    $meter_id = (int)($_POST['meter_id'] ?? 0);

    try {
        $rateRow = $pdo->query("SELECT value FROM bill_settings WHERE setting_key = 'rate_water'")->fetch();
        $water_rate = $rateRow ? (float)$rateRow['value'] : 0;

        if ($action === 'verify' && $meter_id > 0) {
            $corrected = trim($_POST['water_curr'] ?? '');
            if ($corrected !== '' && is_numeric($corrected)) {
                $pdo->prepare("
                    UPDATE bill_meters
                    SET water_curr = ?, 
                        water_rate = ?,
                        water_amt = IF(water_prev IS NOT NULL, (? - water_prev) * ?, NULL),
                        water_status = 'verified', 
                        water_verified_at = NOW()
                    WHERE id = ? AND water_status = 'review'
                ")->execute([$corrected, $water_rate, $corrected, $water_rate, $meter_id]);
            } else {
                $pdo->prepare("
                    UPDATE bill_meters
                    SET water_rate = ?,
                        water_amt = IF(water_curr IS NOT NULL AND water_prev IS NOT NULL, (water_curr - water_prev) * ?, NULL),
                        water_status = 'verified', 
                        water_verified_at = NOW()
                    WHERE id = ? AND water_status = 'review'
                ")->execute([$water_rate, $water_rate, $meter_id]);
            }

        } elseif ($action === 'reject' && $meter_id > 0) {
            $reason = trim($_POST['reject_reason'] ?? '');
            $pdo->prepare("
                UPDATE bill_meters
                SET water_status = 'reject', water_reject_reason = ?
                WHERE id = ? AND water_status = 'review'
            ")->execute([$reason ?: null, $meter_id]);

        } elseif ($action === 'admin_enter') {
            $room_id_p  = (int)($_POST['room_id']   ?? 0);
            $water_curr = trim($_POST['water_curr'] ?? '');
            $cycle_id_p = trim($_POST['cycle_id']   ?? '');

            if ($room_id_p > 0 && is_numeric($water_curr) && $cycle_id_p !== '') {
                $water_prev_post = isset($_POST['water_prev']) && $_POST['water_prev'] !== '' ? trim($_POST['water_prev']) : null;
                
                if ($water_prev_post !== null && is_numeric($water_prev_post)) {
                    $water_prev = $water_prev_post;
                } else {
                    try {
                        $prevStmt = $pdo->prepare("
                            SELECT COALESCE(
                                (SELECT bm_cur0.water_prev FROM bill_meters bm_cur0 WHERE bm_cur0.room_id = :rid0 AND bm_cur0.cycle_id = :cid0),
                                (SELECT bm2.water_curr
                                 FROM bill_meters bm2
                                 WHERE bm2.room_id = :rid
                                   AND bm2.water_status = 'verified'
                                   AND bm2.cycle_id != :cid
                                 ORDER BY bm2.cycle_id DESC LIMIT 1),
                                (SELECT r.water_meter_init FROM rooms r WHERE r.id = :rid2)
                            ) AS water_prev
                        ");
                        $prevStmt->execute(['rid0' => $room_id_p, 'cid0' => $cycle_id_p, 'rid' => $room_id_p, 'cid' => $cycle_id_p, 'rid2' => $room_id_p]);
                        $water_prev = $prevStmt->fetchColumn() ?: null;
                    } catch (PDOException $e2) {
                        $prevStmt = $pdo->prepare("
                            SELECT water_curr FROM bill_meters
                            WHERE room_id = ? AND water_status = 'verified' AND cycle_id != ?
                            ORDER BY cycle_id DESC LIMIT 1
                        ");
                        $prevStmt->execute([$room_id_p, $cycle_id_p]);
                        $water_prev = $prevStmt->fetchColumn() ?: null;
                    }
                }

                $ex = $pdo->prepare("SELECT id FROM bill_meters WHERE cycle_id = ? AND room_id = ? LIMIT 1");
                $ex->execute([$cycle_id_p, $room_id_p]);
                $existing = $ex->fetchColumn();

                $water_amt = null;
                if ($water_prev !== null && is_numeric($water_curr)) {
                    $water_amt = ($water_curr - $water_prev) * $water_rate;
                }

                if ($existing) {
                    $pdo->prepare("
                        UPDATE bill_meters
                        SET water_prev = ?, water_curr = ?,
                            water_rate = ?, water_amt = ?,
                            water_status = 'verified', water_verified_at = NOW(),
                            water_photo = NULL, water_submitted_at = NOW()
                        WHERE id = ?
                    ")->execute([$water_prev, $water_curr, $water_rate, $water_amt, $existing]);
                } else {
                    $pdo->prepare("
                        INSERT INTO bill_meters
                            (cycle_id, room_id, water_prev, water_curr, water_rate, water_amt, water_status, water_submitted_at, water_verified_at)
                        VALUES (?, ?, ?, ?, ?, ?, 'verified', NOW(), NOW())
                    ")->execute([$cycle_id_p, $room_id_p, $water_prev, $water_curr, $water_rate, $water_amt]);
                }

                if (!empty($_POST['ajax'])) {
                    header('Content-Type: application/json');
                    echo json_encode(['ok' => true]);
                    exit;
                }
            }
        }
    } catch (PDOException $e) {
        error_log('meter_verify: ' . $e->getMessage());
        if (!empty($_POST['ajax'])) {
            header('Content-Type: application/json');
            echo json_encode(['ok' => false, 'msg' => 'เกิดข้อผิดพลาดในฐานข้อมูล']);
            exit;
        }
    }

    $keep_dorm  = (int)($_POST['keep_dorm']  ?? 0);
    $keep_floor = (int)($_POST['keep_floor'] ?? 0);
    $qs = http_build_query(array_filter(['dorm_id' => $keep_dorm, 'floor' => $keep_floor]));
    header('Location: meter_verify.php' . ($qs ? '?' . $qs : ''));
    exit;
}

// ====================================================================
// ดึงข้อมูล
// ====================================================================
$cycleRow = $pdo->query("SELECT id, label FROM bill_cycles WHERE is_current = 1 LIMIT 1")->fetch();
$cycle_id    = $cycleRow['id']    ?? null;
$cycle_label = $cycleRow['label'] ?? '–';

$rateRow   = $pdo->query("SELECT value FROM bill_settings WHERE setting_key = 'rate_water' LIMIT 1")->fetch();
$rateWater = $rateRow ? (float)$rateRow['value'] : 0;

// Filter params (GET)
$filter_dorm  = (int)($_GET['dorm_id'] ?? 0);
$filter_floor = (int)($_GET['floor']   ?? 0);

$allDorms = $pdo->query("SELECT id, name FROM dorms ORDER BY name ASC")->fetchAll();

$pendingMeters = [];
$verifiedCount = 0;
$totalRooms    = 0;

if ($cycle_id) {
    // รายการที่รออนุมัติ (พร้อม filter)
    $stmt = $pdo->prepare("
        SELECT bm.id,
               COALESCE(bm.water_prev, r.water_meter_init) AS water_prev,
               bm.water_curr, bm.water_photo,
               bm.water_submitted_at, bm.water_fine,
               r.room_number, r.id AS room_id, r.dorm_id,
               r.status, r.status_note,
               d.name AS dorm_name,
               GROUP_CONCAT(CONCAT(s.name, IFNULL(CONCAT(' (', NULLIF(s.phone, ''), ')'), '')) SEPARATOR ', ') AS student_name
        FROM bill_meters bm
        JOIN rooms r ON r.id = bm.room_id
        JOIN dorms d ON d.id = r.dorm_id
        LEFT JOIN students s ON s.room_id = r.id
        WHERE bm.cycle_id = :cid AND bm.water_status = 'review'
          AND (:fdorm_c = 0 OR r.dorm_id = :fdorm_v)
          AND (:ffloor_c = 0 OR r.floor = :ffloor_v)
        GROUP BY bm.id
        ORDER BY r.dorm_id ASC, r.room_number ASC
    ");
    $stmt->execute([
        'cid'     => $cycle_id,
        'fdorm_c' => $filter_dorm,
        'fdorm_v' => $filter_dorm,
        'ffloor_c' => $filter_floor ?: '0',
        'ffloor_v' => $filter_floor ?: '0',
    ]);
    $pendingMeters = $stmt->fetchAll();

    $vc = $pdo->prepare("SELECT COUNT(*) FROM bill_meters WHERE cycle_id = ? AND water_status = 'verified'");
    $vc->execute([$cycle_id]);
    $verifiedCount = (int)$vc->fetchColumn();

    $tc = $pdo->prepare("SELECT COUNT(*) FROM bill_meters WHERE cycle_id = ? AND water_status IN ('review', 'verified')");
    $tc->execute([$cycle_id]);
    $totalRooms = (int)$tc->fetchColumn();

    // ห้องที่ไม่มีมิเตอร์รอบนี้ และที่ยืนยันแล้ว (เพื่อแก้ไข)
    $allRoomsList = [];
    $pendingCount = 0;
    try {
        $nmStmt = $pdo->prepare("
            SELECT r.id AS room_id, r.room_number, r.status, r.status_note,
                   GROUP_CONCAT(CONCAT(s.name, IFNULL(CONCAT(' (', NULLIF(s.phone, ''), ')'), '')) SEPARATOR ', ') AS student_name,
                   COALESCE(
                       (SELECT bm_cur0.water_prev FROM bill_meters bm_cur0 WHERE bm_cur0.room_id = r.id AND bm_cur0.cycle_id = :cid0),
                       (SELECT bm2.water_curr
                        FROM bill_meters bm2
                        WHERE bm2.room_id = r.id AND bm2.water_status = 'verified'
                          AND bm2.cycle_id != :cid
                        ORDER BY bm2.cycle_id DESC LIMIT 1),
                       r.water_meter_init
                   ) AS water_prev,
                   (SELECT bm_cur.water_curr 
                    FROM bill_meters bm_cur 
                    WHERE bm_cur.room_id = r.id AND bm_cur.cycle_id = :cid2 AND bm_cur.water_status = 'verified') AS curr_val,
                   (SELECT bm_cur.water_photo 
                    FROM bill_meters bm_cur 
                    WHERE bm_cur.room_id = r.id AND bm_cur.cycle_id = :cid4 AND bm_cur.water_status = 'verified') AS water_photo,
                   (SELECT bm_cur.elec_curr 
                    FROM bill_meters bm_cur 
                    WHERE bm_cur.room_id = r.id AND bm_cur.cycle_id = :cid5) AS elec_curr,
                   (SELECT bm_cur2.payment_status 
                    FROM bill_meters bm_cur2 
                    WHERE bm_cur2.room_id = r.id AND bm_cur2.cycle_id = :cid6) AS payment_status
            FROM rooms r
            LEFT JOIN students s ON s.room_id = r.id
            WHERE r.id NOT IN (
                SELECT room_id FROM bill_meters WHERE cycle_id = :cid3 AND water_status = 'review'
            )
              AND (:fdorm_c = 0 OR r.dorm_id = :fdorm_v)
              AND (:ffloor_c = 0 OR r.floor = :ffloor_v)
            GROUP BY r.id
            ORDER BY r.room_number ASC
        ");
        $nmStmt->execute([
            'cid0'    => $cycle_id,
            'cid'     => $cycle_id,
            'cid2'    => $cycle_id,
            'cid3'    => $cycle_id,
            'cid4'    => $cycle_id,
            'cid5'    => $cycle_id,
            'cid6'    => $cycle_id,
            'fdorm_c' => $filter_dorm,
            'fdorm_v' => $filter_dorm,
            'ffloor_c' => $filter_floor ?: '0',
            'ffloor_v' => $filter_floor ?: '0',
        ]);
        $allRoomsList = $nmStmt->fetchAll();
        $unsubmittedReadyCount = 0;
        foreach ($allRoomsList as $rm) {
            if ($rm['curr_val'] === null) {
                $pendingCount++;
                if ($rm['status'] === 'พร้อมใช้งาน' && $rm['elec_curr'] !== null) {
                    $unsubmittedReadyCount++;
                }
            }
        }
    } catch (PDOException $e) {
        $allRoomsList = [];
    }

}

// helper: แปลงวันที่เป็น พ.ศ. ย่อ
function shortDate(?string $dt): string {
    if (!$dt) return '–';
    $ts = strtotime($dt);
    $thMonth = ['', 'ม.ค.', 'ก.พ.', 'มี.ค.', 'เม.ย.', 'พ.ค.', 'มิ.ย.',
                'ก.ค.', 'ส.ค.', 'ก.ย.', 'ต.ค.', 'พ.ย.', 'ธ.ค.'];
    $d = (int)date('j', $ts);
    $m = (int)date('n', $ts);
    $y = (int)date('Y', $ts) + 543 - 2500;
    $t = date('H:i', $ts);
    return "{$d} {$thMonth[$m]} {$y} {$t}";
}

// helper: render digital meter display
function meterDigits(string $num): string {
    $clean = preg_replace('/[^0-9]/', '', explode('.', $num)[0]);
    $clean = str_pad($clean, 5, '0', STR_PAD_LEFT);
    $len   = strlen($clean);
    $out   = '';
    for ($i = 0; $i < $len; $i++) {
        $isLast = ($i === $len - 1);
        $cls    = $isLast ? 'md-digit last' : 'md-digit';
        $out   .= "<span class=\"{$cls}\">{$clean[$i]}</span>";
    }
    return $out;
}

$extra_head = <<<'CSS'
<style>
/* ── Meter verify page ── */
.cycle-badge {
    display: inline-flex; align-items: center; gap: 6px;
    background: #f0fdf4; color: #16a34a;
    border: 1px solid #bbf7d0;
    border-radius: 20px; padding: 5px 14px;
    font-size: 0.85rem; font-weight: 600;
}

.info-banner {
    background: #eff6ff; border: 1px solid #bfdbfe;
    border-radius: 12px; padding: 12px 16px;
    font-size: 0.85rem; color: #1d4ed8;
    display: flex; align-items: flex-start; gap: 10px;
    margin-bottom: 24px;
}
.info-banner i { flex-shrink: 0; margin-top: 2px; }

.stat-strip {
    display: flex; gap: 12px; margin-bottom: 24px; flex-wrap: wrap;
}
.stat-chip {
    background: white; border-radius: 12px;
    padding: 12px 18px; border: 1px solid #e2e8f0;
    box-shadow: 0 1px 4px rgba(0,0,0,.04);
    display: flex; align-items: center; gap: 10px;
}
.stat-chip .sc-icon {
    width: 36px; height: 36px; border-radius: 10px;
    display: flex; align-items: center; justify-content: center;
    font-size: 1rem; flex-shrink: 0;
}
.stat-chip .sc-num  { font-size: 1.25rem; font-weight: 700; color: #1e293b; }
.stat-chip .sc-lbl  { font-size: 0.75rem; color: #94a3b8; }

/* ── Meter card ── */
.meter-card {
    background: white; border-radius: 18px;
    border: 1px solid #e2e8f0;
    box-shadow: 0 2px 8px rgba(0,0,0,.05);
    overflow: hidden;
    transition: box-shadow .2s;
}
.meter-card:hover { box-shadow: 0 4px 16px rgba(0,0,0,.08); }

.mc-head {
    padding: 14px 18px;
    display: flex; align-items: center; gap: 12px;
    border-bottom: 1px solid #f1f5f9;
}
.room-tag {
    background: #ccfbf1; color: #0d9488;
    border-radius: 8px; padding: 4px 10px;
    font-size: 0.82rem; font-weight: 700;
    flex-shrink: 0;
}
.mc-name  { font-weight: 600; font-size: 0.95rem; color: #1e293b; }
.mc-time  { font-size: 0.75rem; color: #94a3b8; margin-top: 1px; }

.mc-body  { padding: 16px 18px; display: flex; gap: 16px; align-items: flex-start; }

/* photo box */
.photo-box {
    width: 160px; flex-shrink: 0;
    border-radius: 12px; overflow: hidden;
    background: #f8fafc; position: relative;
}
.photo-box img {
    width: 100%; aspect-ratio: 1/1;
    object-fit: cover; display: block;
}
.photo-box .photo-label {
    text-align: center; padding: 6px 0;
    font-size: 0.72rem; color: #94a3b8;
    background: white;
}

/* digital meter overlay */
.meter-overlay {
    position: absolute; bottom: 28px; left: 50%;
    transform: translateX(-50%);
    background: #111; border-radius: 6px;
    padding: 4px 6px;
    display: flex; align-items: center; gap: 2px;
    box-shadow: 0 2px 8px rgba(0,0,0,.5);
}
.md-digit {
    display: inline-flex; align-items: center; justify-content: center;
    width: 22px; height: 28px;
    background: #1a1a1a; color: #f5f5f5;
    border-radius: 3px; font-size: 0.95rem;
    font-weight: 700; font-family: 'Courier New', monospace;
    border: 1px solid #333;
}
.md-digit.last {
    background: #dc2626; color: white;
    border-color: #dc2626;
}
.meter-unit {
    font-size: 0.65rem; color: #9ca3af;
    margin-left: 3px; align-self: flex-end; padding-bottom: 3px;
}

/* no-image placeholder */
.no-photo {
    width: 100%; aspect-ratio: 1/1;
    display: flex; flex-direction: column;
    align-items: center; justify-content: center;
    background: #f1f5f9; color: #94a3b8; gap: 6px;
    font-size: 0.78rem;
}
.no-photo i { font-size: 1.8rem; }

/* reading table */
.reading-table { flex: 1; min-width: 0; }
.reading-table table { width: 100%; border-collapse: collapse; }
.reading-table td {
    padding: 7px 0; border-bottom: 1px solid #f1f5f9;
    font-size: 0.88rem; vertical-align: middle;
}
.reading-table td:first-child { color: #64748b; width: 55%; }
.reading-table td:last-child   { text-align: right; font-weight: 600; color: #1e293b; }
.reading-table tr:last-child td { border-bottom: none; }
.reading-table .td-units { color: #0d9488 !important; font-size: 0.98rem; }
.reading-table .td-amount { color: #1e293b !important; }
.reading-table .td-na { color: #94a3b8 !important; font-weight: 400; font-size: 0.82rem; }

/* action buttons */
.mc-footer {
    padding: 14px 18px;
    border-top: 1px solid #f1f5f9;
    display: flex; gap: 10px;
}
.btn-reject {
    flex: 1; border: 1.5px solid #e2e8f0;
    background: white; color: #ef4444;
    border-radius: 10px; padding: 10px;
    font-size: 0.88rem; font-weight: 600;
    font-family: 'Kanit', sans-serif;
    cursor: pointer; transition: all .2s;
    display: flex; align-items: center; justify-content: center; gap: 6px;
}
.btn-reject:hover { background: #fff1f2; border-color: #fecaca; }
.btn-verify {
    flex: 2; border: none;
    background: linear-gradient(135deg, #0d9488, #0891b2);
    color: white; border-radius: 10px; padding: 10px;
    font-size: 0.88rem; font-weight: 600;
    font-family: 'Kanit', sans-serif;
    cursor: pointer; transition: opacity .2s;
    display: flex; align-items: center; justify-content: center; gap: 6px;
    box-shadow: 0 2px 8px rgba(13,148,136,.25);
}
.btn-verify:hover { opacity: .9; }

/* empty state */
.empty-state {
    text-align: center; padding: 60px 20px;
    color: #94a3b8;
}
.empty-state i { font-size: 3rem; margin-bottom: 12px; display: block; }
.empty-state h5 { font-weight: 600; color: #475569; margin-bottom: 6px; }

/* filter bar */
.filter-bar {
    background: white; border-radius: 14px;
    border: 1px solid #e2e8f0;
    padding: 14px 18px; margin-bottom: 20px;
    display: flex; align-items: center; gap: 10px; flex-wrap: wrap;
}
.filter-bar label { font-size: 0.82rem; color: #64748b; font-weight: 600; white-space: nowrap; }
.col-room { width: 1%; }
.col-prev { width: 1%; white-space: nowrap; }
.filter-select {
    border: 1.5px solid #e2e8f0; border-radius: 8px;
    padding: 7px 12px; font-size: 0.88rem;
    font-family: 'Kanit', sans-serif; color: #334155;
    background: #f8fafc; outline: none;
    transition: border-color .2s;
    cursor: pointer;
}
.filter-select:focus { border-color: #0d9488; background: white; }
.btn-filter {
    border: none; background: #0d9488; color: white;
    border-radius: 8px; padding: 8px 18px;
    font-size: 0.85rem; font-weight: 600;
    font-family: 'Kanit', sans-serif; cursor: pointer;
    display: inline-flex; align-items: center; gap: 5px;
    transition: opacity .2s;
}
.btn-filter:hover { opacity: .88; }
.btn-filter-clear {
    font-size: 0.82rem; color: #94a3b8;
    text-decoration: none; padding: 8px 10px;
    border-radius: 8px; transition: color .2s;
    display: inline-flex; align-items: center; gap: 4px;
}
.btn-filter-clear:hover { color: #ef4444; }
.filter-active-tag {
    background: #f0fdfa; color: #0d9488;
    border: 1px solid #99f6e4; border-radius: 20px;
    padding: 3px 10px; font-size: 0.78rem; font-weight: 600;
    display: inline-flex; align-items: center; gap: 5px;
}

/* section divider */
.section-divider {
    display: flex; align-items: center; gap: 10px;
    font-size: 0.95rem; font-weight: 600; color: #334155;
    margin: 28px 0 16px 0;
}
.section-divider::after {
    content: ''; flex: 1; height: 1px; background: #e2e8f0;
}

/* admin enter table */
.admin-enter-table { width: 100%; border-collapse: collapse; }
.admin-enter-table th {
    font-size: 0.78rem; font-weight: 600; color: #64748b;
    text-transform: uppercase; letter-spacing: .03em;
    background: #f8fafc; padding: 10px 16px;
    border-bottom: 1px solid #e2e8f0; text-align: left;
}
.admin-enter-table td {
    padding: 10px 16px; border-bottom: 1px solid #f1f5f9;
    vertical-align: top; font-size: 0.88rem; color: #334155;
}
.admin-enter-table tr:last-child td { border-bottom: none; }
.admin-enter-table tr:hover td { background: #f8fafc; }

.room-pill {
    background: #f0fdf4; color: #0d9488;
    border-radius: 6px; padding: 2px 8px;
    font-size: 0.82rem; font-weight: 700;
}
.prev-chip {
    background: #f1f5f9; color: #475569;
    border-radius: 6px; padding: 2px 8px;
    font-size: 0.8rem;
}
.curr-input {
    border: 1.5px solid #e2e8f0; border-radius: 8px;
    padding: 7px 12px; font-size: 0.9rem;
    font-family: 'Kanit', sans-serif; color: #1e293b;
    width: 90px; background: #f8fafc;
    transition: border-color .2s, box-shadow .2s;
    outline: none;
}
.curr-input:focus {
    border-color: #0d9488;
    box-shadow: 0 0 0 3px rgba(13,148,136,.12);
    background: white;
}
.btn-admin-save {
    border: none; background: #0d9488; color: white;
    border-radius: 8px; padding: 7px 18px;
    font-size: 0.85rem; font-weight: 600;
    font-family: 'Kanit', sans-serif; cursor: pointer;
    transition: opacity .2s, background .2s;
    display: inline-flex; align-items: center; gap: 5px;
    white-space: nowrap;
}
.btn-admin-save:hover:not(:disabled) { opacity: .88; }
.btn-admin-save:disabled { background: #cbd5e1 !important; cursor: not-allowed !important; opacity: 1; }

@media (max-width: 768px) {
    .admin-enter-table th, .admin-enter-table td { padding: 4px 1px !important; font-size: 0.78rem !important; }
    .col-room { width: 1% !important; white-space: nowrap !important; }
    .status-note-text { white-space: normal !important; word-break: break-word !important; min-width: 80px; }
    .curr-input { width: 60px !important; padding: 4px 4px !important; font-size: 0.85rem !important; }
    .btn-admin-save { padding: 4px 6px !important; font-size: 0.75rem !important; }
}
</style>

CSS;

include 'includes/header.php';
?>

<div class="page-header">
    <div>
        <h2><i class="bi bi-droplet-fill me-2" style="color:#0d9488;"></i>ตรวจสอบค่าน้ำ</h2>
        <p class="page-desc">เทียบรูปถ่ายมิเตอร์กับตัวเลขที่ผู้เช่าส่ง</p>
    </div>
    <span class="cycle-badge">
        <i class="bi bi-calendar3"></i> <?= htmlspecialchars($cycle_label) ?>
    </span>
</div>

<!-- Filter bar -->
<form method="GET" action="meter_verify.php" class="filter-bar">
    <label><i class="bi bi-building me-1"></i>หอพัก</label>
    <select name="dorm_id" class="filter-select">
        <option value="0">— ทั้งหมด —</option>
        <?php foreach ($allDorms as $d): ?>
        <option value="<?= $d['id'] ?>" <?= $filter_dorm == $d['id'] ? 'selected' : '' ?>>
            <?= htmlspecialchars($d['name']) ?>
        </option>
        <?php endforeach; ?>
    </select>

    <label><i class="bi bi-layers me-1"></i>ชั้น</label>
    <select name="floor" class="filter-select">
        <option value="0">— ทุกชั้น —</option>
        <?php for ($f = 1; $f <= 4; $f++): ?>
        <option value="<?= $f ?>" <?= $filter_floor == $f ? 'selected' : '' ?>>ชั้น <?= $f ?></option>
        <?php endfor; ?>
    </select>

    <button type="submit" class="btn-filter">
        <i class="bi bi-funnel-fill"></i> กรอง
    </button>
    
    <button type="button" class="btn-filter" id="btnToggleIssues" onclick="toggleIssues()" style="background:#fef2f2;color:#ef4444;border:1px solid #fca5a5;margin-left:auto;">
        <i class="bi bi-exclamation-triangle-fill"></i> ดูเฉพาะห้องที่มีปัญหา
    </button>

    <?php if ($filter_dorm || $filter_floor): ?>
    <a href="meter_verify.php" class="btn-filter-clear">
        <i class="bi bi-x-circle"></i> ล้างตัวกรอง
    </a>
    <?php foreach ($allDorms as $d): ?>
        <?php if ($d['id'] == $filter_dorm): ?>
        <span class="filter-active-tag"><i class="bi bi-building"></i> <?= htmlspecialchars($d['name']) ?></span>
        <?php endif; ?>
    <?php endforeach; ?>
    <?php if ($filter_floor): ?>
    <span class="filter-active-tag"><i class="bi bi-layers"></i> ชั้น <?= $filter_floor ?></span>
    <?php endif; ?>
    <?php endif; ?>
</form>

<!-- Info banner -->
<div class="info-banner">
    <i class="bi bi-info-circle-fill"></i>
    <span>เทียบรูปถ่ายหน้าปัดที่ผู้เช่าส่งมา กับตัวเลขที่พิมพ์ หากไม่ตรงหรือรูปไม่ชัด กด <strong>"ตีกลับ"</strong> เพื่อให้ส่งใหม่</span>
</div>

<!-- Stat strip -->
<div class="stat-strip">
    <div class="stat-chip">
        <div class="sc-icon" style="background:#fef3c7;color:#d97706;"><i class="bi bi-hourglass-split"></i></div>
        <div>
            <div class="sc-num"><?= count($pendingMeters) ?></div>
            <div class="sc-lbl">รออนุมัติ</div>
        </div>
    </div>
    <div class="stat-chip">
        <div class="sc-icon" style="background:#dcfce7;color:#16a34a;"><i class="bi bi-check-circle-fill"></i></div>
        <div>
            <div class="sc-num"><?= $verifiedCount ?></div>
            <div class="sc-lbl">ยืนยันแล้ว</div>
        </div>
    </div>
    <div class="stat-chip">
        <div class="sc-icon" style="background:#f0f9ff;color:#0ea5e9;"><i class="bi bi-houses-fill"></i></div>
        <div>
            <div class="sc-num"><?= $totalRooms ?></div>
            <div class="sc-lbl">ส่งมาทั้งหมด</div>
        </div>
    </div>
    <div class="stat-chip">
        <div class="sc-icon" style="background:#fffbeb;color:#d97706;"><i class="bi bi-clock-history"></i></div>
        <div>
            <div class="sc-num"><?= $unsubmittedReadyCount ?? 0 ?></div>
            <div class="sc-lbl">ยังไม่ส่ง</div>
        </div>
    </div>
</div>

<?php if (!$cycle_id): ?>
<div class="panel">
    <div class="panel-body">
        <div class="empty-state">
            <i class="bi bi-calendar-x"></i>
            <h5>ไม่พบรอบบิลที่ใช้งานอยู่</h5>
            <p style="font-size:.88rem;">กรุณาตั้งค่ารอบบิลปัจจุบันก่อน</p>
        </div>
    </div>
</div>

<?php elseif (empty($pendingMeters)): ?>
<div class="panel">
    <div class="panel-body">
        <div class="empty-state">
            <i class="bi bi-check2-all" style="color:#0d9488;"></i>
            <h5 style="color:#0d9488;">ไม่มีรายการรออนุมัติ</h5>
            <p style="font-size:.88rem;">ทุกห้องได้รับการตรวจสอบเรียบร้อยแล้ว หรือยังไม่มีการส่งค่ามิเตอร์</p>
        </div>
    </div>
</div>

<?php else: ?>

<div class="row g-3">
<?php foreach ($pendingMeters as $m):
    $curr   = $m['water_curr']  !== null ? (float)$m['water_curr']  : null;
    $prev   = $m['water_prev']  !== null ? (float)$m['water_prev']  : null;
    $units  = ($curr !== null && $prev !== null) ? $curr - $prev : null;
    $amount = ($units !== null && $rateWater > 0) ? $units * $rateWater : null;
    $fine   = $m['water_fine'] !== null ? (float)$m['water_fine'] : 0;
    $photoUrl = $m['water_photo'] ? '../' . htmlspecialchars($m['water_photo']) : null;
?>
<div class="col-12 col-xl-6">
    <div class="meter-card">

        <!-- head -->
        <div class="mc-head">
            <span class="room-tag"><?= htmlspecialchars($m['room_number']) ?></span>
            <div>
                <div class="mc-name"><?= htmlspecialchars($m['student_name'] ?? 'ไม่ระบุชื่อ') ?></div>
                <div class="mc-time">ส่งเมื่อ <?= shortDate($m['water_submitted_at']) ?></div>
            </div>
            <div class="ms-auto text-end">
                <?php
                $sText = $m['status'];
                $bg = $sText === 'พร้อมใช้งาน' ? '#f0fdf4' : (in_array($sText, ['ห้องว่าง', 'ห้องสำรอง', 'ห้องอาจารย์']) ? '#f1f5f9' : '#fef2f2');
                $col = $sText === 'พร้อมใช้งาน' ? '#16a34a' : (in_array($sText, ['ห้องว่าง', 'ห้องสำรอง', 'ห้องอาจารย์']) ? '#64748b' : '#ef4444');
                ?>
                <span class="badge" style="background:<?= $bg ?>;color:<?= $col ?>;font-weight:normal;"><?= htmlspecialchars($sText) ?></span>
                <?php if (!empty($m['status_note'])): ?>
                    <div style="font-size:0.75rem;color:#ef4444;margin-top:4px;">
                        <i class="bi bi-info-circle"></i> <?= htmlspecialchars($m['status_note']) ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- body -->
        <div class="mc-body">

            <!-- photo + meter overlay -->
            <div class="photo-box">
                <?php if ($photoUrl): ?>
                    <img src="<?= $photoUrl ?>" alt="รูปมิเตอร์"
                         style="cursor:zoom-in;"
                         onclick="openPhoto('<?= $photoUrl ?>')">
                <?php else: ?>
                    <div class="no-photo">
                        <i class="bi bi-image-fill"></i>
                        ไม่มีรูปภาพ
                    </div>
                <?php endif; ?>
                <div class="photo-label">รูปจากผู้เช่า</div>
            </div>

            <!-- reading detail -->
            <div class="reading-table">
                <table>
                    <tr>
                        <td>เลขที่พิมพ์</td>
                        <td><?= $curr !== null ? number_format($curr, 0) : '<span class="td-na">–</span>' ?></td>
                    </tr>
                    <tr>
                        <td>ครั้งก่อน</td>
                        <td><?= $prev !== null ? number_format($prev, 0) : '<span class="td-na">ไม่มีข้อมูล</span>' ?></td>
                    </tr>
                    <tr>
                        <td>ใช้ไป</td>
                        <td class="td-units">
                            <?php if ($units !== null): ?>
                                <?= number_format($units, 0) ?> <span style="font-size:.8rem;font-weight:400;">หน่วย</span>
                            <?php else: ?>
                                <span class="td-na">คำนวณไม่ได้</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <td>เป็นเงิน</td>
                        <td class="td-amount">
                            <?php if ($amount !== null): ?>
                                ฿<?= number_format($amount, 0) ?>
                            <?php else: ?>
                                <span class="td-na">–</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php if ($fine > 0): ?>
                    <tr>
                        <td style="color:#ef4444;">ค่าปรับล่าช้า</td>
                        <td class="td-amount" style="color:#ef4444;">
                            ฿<?= number_format($fine, 0) ?>
                        </td>
                    </tr>
                    <?php endif; ?>
                </table>
            </div>
        </div>

        <!-- footer buttons -->
        <div class="mc-footer">
            <button class="btn-reject"
                    onclick="openReject(<?= $m['id'] ?>, '<?= htmlspecialchars($m['room_number']) ?>')">
                <i class="bi bi-x-circle"></i> ตีกลับ
            </button>
            <button class="btn-verify"
                    onclick="confirmVerify(<?= $m['id'] ?>, '<?= htmlspecialchars($m['room_number']) ?>', <?= $curr ?? 0 ?>, '<?= $photoUrl ? addslashes($photoUrl) : '' ?>')">
                <i class="bi bi-check-circle"></i> ยืนยันค่าน้ำ
            </button>
        </div>

    </div>
</div>
<?php endforeach; ?>
</div>

<?php endif; ?>

<!-- ====================================================== -->
<!-- ผู้ดูแลกรอกมิเตอร์แทน -->
<!-- ====================================================== -->
<?php if ($cycle_id && !empty($allRoomsList)): ?>

<div class="section-divider">
    <i class="bi bi-pencil-square" style="color:#0d9488;"></i>
    กรอกมิเตอร์โดยผู้ดูแล (<?= count($allRoomsList) ?> ห้อง)
</div>

<div class="panel">
    <div class="panel-header">
        <span class="panel-title">
            <i class="bi bi-pencil-square"></i> รายชื่อห้องสำหรับการกรอกค่าน้ำ
        </span>
        <span style="font-size:.8rem;color:#94a3b8;">กรอกเลขแล้วกด "บันทึก" (สามารถแก้ไขที่ยืนยันไปแล้วได้)</span>
    </div>
    <div class="table-responsive">
        <table class="admin-enter-table">
            <thead>
                <tr>
                    <th>ห้อง</th>
                    <th>เลขครั้งก่อน</th>
                    <th colspan="2">เลขปัจจุบัน</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($allRoomsList as $nr): 
                $isStatusIssue = ($nr['status'] === 'พร้อมใช้งาน' && !empty($nr['status_note'])) ? 1 : 0;
            ?>
                <tr id="nmrow-<?= $nr['room_id'] ?>" data-status-issue="<?= $isStatusIssue ?>">
                    <td>
                        <div style="display:flex; flex-direction:column; align-items:flex-start; gap:6px;">
                            <div style="display:flex; align-items:center; gap:8px;">
                            <span class="room-pill"><?= htmlspecialchars($nr['room_number']) ?></span>
                            <?php if (!empty($nr['water_photo'])): ?>
                                <i class="bi bi-image" style="color:#0ea5e9; cursor:pointer; font-size:1.1rem;" 
                                   onclick="openPhoto('../<?= htmlspecialchars($nr['water_photo']) ?>')" title="ดูรูปภาพ"></i>
                            <?php endif; ?>
                            
                            </div>
                            <?php 
                            $sText2 = $nr['status'];
                            if ($sText2 !== 'พร้อมใช้งาน'):
                                $bg2 = in_array($sText2, ['ห้องว่าง', 'ห้องสำรอง', 'ห้องอาจารย์']) ? '#f1f5f9' : '#fef2f2';
                                $col2 = in_array($sText2, ['ห้องว่าง', 'ห้องสำรอง', 'ห้องอาจารย์']) ? '#64748b' : '#ef4444';
                            ?>
                                <span class="badge" style="background:<?= $bg2 ?>;color:<?= $col2 ?>;font-weight:normal;"><?= htmlspecialchars($sText2) ?></span>
                            <?php endif; ?>
                        </div>
                        <?php if (!empty($nr['status_note'])): ?>
                            <div class="status-note-text" style="font-size:0.75rem;color:#ef4444;margin-top:4px;">
                                <i class="bi bi-info-circle"></i> <?= htmlspecialchars($nr['status_note']) ?>
                            </div>
                        <?php endif; ?>
                    </td>
                    <td class="col-prev">
                        <?php 
                        $is_paid = in_array($nr['payment_status'], ['pending', 'confirmed']);
                        ?>
                        <input type="number" name="water_prev" form="form-water-<?= $nr['room_id'] ?>" class="curr-input" style="width:90px;"
                               value="<?= $nr['water_prev'] !== null ? (int)$nr['water_prev'] : '' ?>"
                               placeholder="0" min="0" step="1" inputmode="numeric"
                               oninput="calcCost(this, <?= $rateWater ?>)"
                               <?= $is_paid ? 'disabled' : '' ?>>
                    </td>
                    <td colspan="2">
                        <form id="form-water-<?= $nr['room_id'] ?>" onsubmit="saveAdminMeter(this, event)" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                            <input type="hidden" name="action"   value="admin_enter">
                            <input type="hidden" name="ajax"     value="1">
                            <input type="hidden" name="room_id"  value="<?= $nr['room_id'] ?>">
                            <input type="hidden" name="cycle_id" value="<?= htmlspecialchars($cycle_id) ?>">
                            <input type="number" name="water_curr" class="curr-input"
                                   value="<?= $nr['curr_val'] !== null ? (int)$nr['curr_val'] : '' ?>"
                                   placeholder="0" min="0" step="1" inputmode="numeric" required
                                   oninput="calcCost(this, <?= $rateWater ?>)"
                                   <?= $is_paid ? 'disabled' : '' ?>>
                            <button type="submit" class="btn-admin-save" <?= $is_paid ? 'disabled style="background:#cbd5e1;cursor:not-allowed;"' : '' ?>>
                                <?= $is_paid ? 'ชำระเงินแล้ว' : 'บันทึก' ?>
                            </button>
                            <div class="cost-preview" style="font-size:0.85rem;color:#64748b;margin-left:4px;min-width:100px;">
                                <?php if ($nr['curr_val'] !== null && $nr['water_prev'] !== null && $nr['curr_val'] >= $nr['water_prev']): ?>
                                    ใช้ <?= (int)$nr['curr_val'] - (int)$nr['water_prev'] ?> หน่วย (<?= number_format(((int)$nr['curr_val'] - (int)$nr['water_prev']) * $rateWater, 0) ?> บ.)
                                <?php endif; ?>
                            </div>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php endif; ?>

<!-- Hidden forms -->
<form id="verifyForm" method="POST" style="display:none;">
    <input type="hidden" name="action" value="verify">
    <input type="hidden" name="meter_id"   id="verifyMeterId">
    <input type="hidden" name="water_curr" id="verifyCurr">
    <input type="hidden" name="keep_dorm"  value="<?= $filter_dorm ?>">
    <input type="hidden" name="keep_floor" value="<?= $filter_floor ?>">
</form>

<form id="rejectForm" method="POST" style="display:none;">
    <input type="hidden" name="action" value="reject">
    <input type="hidden" name="meter_id" id="rejectMeterId">
    <input type="hidden" name="reject_reason" id="rejectReason">
    <input type="hidden" name="keep_dorm"  value="<?= $filter_dorm ?>">
    <input type="hidden" name="keep_floor" value="<?= $filter_floor ?>">
</form>

<!-- Photo modal -->
<div id="photoModal" onclick="closePhoto()"
     style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.85);z-index:9999;
            align-items:center;justify-content:center;cursor:zoom-out;">
    <img id="photoModalImg" src="" alt=""
         style="max-width:90vw;max-height:90vh;border-radius:12px;box-shadow:0 8px 40px rgba(0,0,0,.5);">
</div>

<?php
$extra_scripts = <<<'JS'
<script>
document.addEventListener("DOMContentLoaded", function() { 
    var scrollpos = sessionStorage.getItem('scrollpos_meter_verify');
    if (scrollpos) {
        window.scrollTo(0, scrollpos);
        sessionStorage.removeItem('scrollpos_meter_verify');
    }
});
window.addEventListener("beforeunload", function () {
    sessionStorage.setItem('scrollpos_meter_verify', window.scrollY);
});

function confirmVerify(id, room, currVal, photoUrl) {
    const photoHtml = photoUrl
        ? `<div style="margin-bottom:14px;">
               <img src="${photoUrl}" alt="รูปมิเตอร์"
                    style="width:100%;max-height:220px;object-fit:contain;
                           border-radius:10px;border:1px solid #e2e8f0;cursor:zoom-in;"
                    onclick="openPhoto('${photoUrl}')">
               <div style="font-size:0.72rem;color:#94a3b8;margin-top:4px;">รูปจากผู้เช่า — คลิกขยาย</div>
           </div>`
        : `<div style="margin-bottom:14px;padding:20px;background:#f1f5f9;border-radius:10px;
                       color:#94a3b8;font-size:.85rem;text-align:center;">
               <i class="bi bi-image" style="font-size:1.5rem;display:block;margin-bottom:4px;"></i>
               ไม่มีรูปภาพ
           </div>`;

    Swal.fire({
        title: 'ยืนยันค่าน้ำ',
        html: `<div style="text-align:left;">
                   <div style="font-size:.82rem;color:#64748b;margin-bottom:10px;">ห้อง <strong style="color:#1e293b;">${room}</strong></div>
                   ${photoHtml}
                   <label style="font-size:.82rem;color:#64748b;font-family:Kanit,sans-serif;">
                       เลขมิเตอร์ (แก้ไขได้หากผู้เช่าพิมผิด)
                   </label>
                   <input id="swalCurrInput" type="number" value="${currVal}"
                          step="1" inputmode="numeric" min="0"
                          class="swal2-input" style="font-family:Kanit,sans-serif;margin-top:6px;">
               </div>`,
        width: 420,
        icon: 'question',
        showCancelButton: true,
        confirmButtonText: '<i class="bi bi-check-circle me-1"></i>ยืนยัน',
        cancelButtonText: 'ยกเลิก',
        confirmButtonColor: '#0d9488',
        cancelButtonColor: '#94a3b8',
        preConfirm: () => {
            const val = document.getElementById('swalCurrInput').value.trim();
            if (!val || isNaN(val)) {
                Swal.showValidationMessage('กรุณากรอกเลขมิเตอร์ให้ถูกต้อง');
                return false;
            }
            return val;
        },
        didOpen: () => {
            const inp = document.getElementById('swalCurrInput');
            inp.focus(); inp.select();
        }
    }).then(r => {
        if (r.isConfirmed) {
            document.getElementById('verifyMeterId').value = id;
            document.getElementById('verifyCurr').value    = r.value;
            document.getElementById('verifyForm').submit();
        }
    });
}

function openReject(id, room) {
    Swal.fire({
        title: 'ตีกลับค่ามิเตอร์',
        html: `ห้อง <strong>${room}</strong><br>
               <div style="margin-top:10px;">
                   <textarea id="rejectReasonInput" class="swal2-textarea"
                             placeholder="ระบุเหตุผล เช่น รูปไม่ชัด, ตัวเลขไม่ตรงกับรูป..."
                             style="margin:0;height:100px;font-family:Kanit,sans-serif;"></textarea>
               </div>`,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: '<i class="bi bi-arrow-counterclockwise me-1"></i>ตีกลับ',
        cancelButtonText: 'ยกเลิก',
        confirmButtonColor: '#ef4444',
        cancelButtonColor: '#94a3b8',
        preConfirm: () => {
            return document.getElementById('rejectReasonInput').value.trim();
        }
    }).then(r => {
        if (r.isConfirmed) {
            document.getElementById('rejectMeterId').value = id;
            document.getElementById('rejectReason').value  = r.value || '';
            document.getElementById('rejectForm').submit();
        }
    });
}

function openPhoto(url) {
    const modal = document.getElementById('photoModal');
    document.getElementById('photoModalImg').src = url;
    modal.style.display = 'flex';
}
function closePhoto() {
    document.getElementById('photoModal').style.display = 'none';
}
document.addEventListener('keydown', e => { if (e.key === 'Escape') closePhoto(); });

function calcCost(input, rate) {
    const form = input.closest('form') || document.getElementById(input.getAttribute('form'));
    if (!form) return;
    const preview = form.querySelector('.cost-preview');
    const row = input.closest('tr') || form.closest('tr');
    const btn = form.querySelector('.btn-admin-save');
    const isPaid = btn && btn.innerText.includes('ชำระเงินแล้ว');

    if (isPaid) {
        if (btn) btn.disabled = true;
        return;
    }

    if (!preview) return;
    
    const currInput = form.elements['water_curr'];
    const prevInput = form.elements['water_prev'];
    
    const currStr = currInput ? currInput.value.trim() : '';
    if (currStr === '') {
        preview.innerHTML = '';
        if (row) row.style.background = '';
        if (btn) btn.disabled = true;
        return;
    }

    const curr = parseInt(currStr);
    const prev = prevInput && prevInput.value.trim() !== '' ? parseInt(prevInput.value.trim()) : 0;

    if (isNaN(curr) || curr < prev) {
        preview.innerHTML = '<span style="color:#ef4444;">ค่าน้ำน้อยกว่าครั้งก่อน ไม่ถูกต้อง</span>';
        if (row) row.style.background = '#fee2e2';
        if (btn) btn.disabled = true;
        return;
    }
    
    const units = curr - prev;
    const cost = units * rate;
    
    if (cost > 1000) {
        preview.innerHTML = `<span style="color:#ef4444;">ใช้ไป ${units} หน่วย (${cost.toLocaleString()} บ.) - ค่าน้ำมากกว่าปกติ</span>`;
        row.style.background = '#fee2e2';
        if (btn) btn.disabled = true;
    } else if (cost === 0) {
        preview.innerHTML = `<span style="color:#ef4444;">ใช้ไป ${units} หน่วย (${cost.toLocaleString()} บ.) - ค่าน้ำเป็น 0</span>`;
        row.style.background = '#fee2e2';
        if (btn) btn.disabled = true;
    } else {
        preview.innerHTML = `ใช้ไป ${units} หน่วย (${cost.toLocaleString()} บ.)`;
        row.style.background = '';
        if (btn) btn.disabled = false;
    }
    
    // สำหรับ filter แถวที่มีปัญหา
    if (cost > 1000 || cost === 0) {
        row.classList.add('has-issue');
        if (typeof showingOnlyIssues !== 'undefined' && showingOnlyIssues) {
            row.style.display = '';
        }
    } else {
        row.classList.remove('has-issue');
        if (typeof showingOnlyIssues !== 'undefined' && showingOnlyIssues) {
            const hasStatusIssue = row.getAttribute('data-status-issue') === '1';
            if (!hasStatusIssue) row.style.display = 'none';
        }
    }
}

let showingOnlyIssues = false;
function toggleIssues() {
    showingOnlyIssues = !showingOnlyIssues;
    const btn = document.getElementById('btnToggleIssues');
    if (showingOnlyIssues) {
        btn.style.background = '#ef4444';
        btn.style.color = '#fff';
        btn.innerHTML = '<i class="bi bi-card-list"></i> ดูห้องทั้งหมด';
    } else {
        btn.style.background = '#fef2f2';
        btn.style.color = '#ef4444';
        btn.innerHTML = '<i class="bi bi-exclamation-triangle-fill"></i> ดูเฉพาะห้องที่มีปัญหา';
    }
    
    document.querySelectorAll('.admin-enter-table tbody tr').forEach(tr => {
        if (showingOnlyIssues) {
            const hasStatusIssue = tr.getAttribute('data-status-issue') === '1';
            tr.style.display = (tr.classList.contains('has-issue') || hasStatusIssue) ? '' : 'none';
        } else {
            tr.style.display = '';
        }
    });
}

document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('.curr-input').forEach(input => {
        if (input.value !== '') {
            input.dispatchEvent(new Event('input'));
        }
    });
});

async function saveAdminMeter(form, event) {
    event.preventDefault();
    const btn  = form.querySelector('button[type=submit]');
    if (btn.disabled) return;
    const orig = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<span style="display:inline-block;width:14px;height:14px;border:2px solid #fff;border-top-color:transparent;border-radius:50%;animation:spin .6s linear infinite;"></span>';

    try {
        const res  = await fetch('meter_verify.php', { method: 'POST', body: new FormData(form) });
        const data = await res.json();
        if (data.ok) {
            const row = form.closest('tr');
            const nextInput = row.nextElementSibling?.querySelector('input[name="water_curr"]');
            
            // เปลี่ยนปุ่มเป็นสถานะสำเร็จชั่วคราว
            btn.innerHTML = '<i class="bi bi-check-circle-fill"></i> สำเร็จ';
            btn.style.background = '#10b981';
            btn.style.borderColor = '#10b981';
            
            setTimeout(() => { 
                btn.innerHTML = orig; 
                btn.style.background = '';
                btn.style.borderColor = '';
                btn.disabled = false;
            }, 1500);

            // อัปเดตตัวเลข stat ทันที
            const verifiedElem = document.querySelectorAll('.sc-num')[1];
            const totalElem = document.querySelectorAll('.sc-num')[2];
            if (orig.indexOf('บันทึก') !== -1 && btn.closest('form').querySelector('input[name="water_curr"]').defaultValue === '') {
                if (verifiedElem) verifiedElem.innerText = parseInt(verifiedElem.innerText) + 1;
                if (totalElem) totalElem.innerText = parseInt(totalElem.innerText) + 1;
                btn.closest('form').querySelector('input[name="water_curr"]').defaultValue = 'entered';
            }

            if (nextInput) setTimeout(() => { nextInput.focus(); nextInput.select(); }, 100);
        } else {
            btn.disabled = false;
            btn.innerHTML = orig;
            Swal.fire({ icon: 'error', title: 'เกิดข้อผิดพลาด', text: data.msg || 'กรุณาลองใหม่', confirmButtonColor: '#0d9488' });
        }
    } catch(e) {
        btn.disabled = false;
        btn.innerHTML = orig;
        Swal.fire({ icon: 'error', title: 'เกิดข้อผิดพลาด', text: 'กรุณาลองใหม่', confirmButtonColor: '#0d9488' });
    }
}
</script>
<style>
@keyframes spin { to { transform: rotate(360deg); } }
</style>
JS;

include 'includes/footer.php';
?>
