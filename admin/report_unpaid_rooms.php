<?php
require_once 'includes/auth_check.php';
require_once '../connect.php';

$page_title   = 'ห้องที่ค้างชำระ';
$current_page = 'report_unpaid_rooms';

// ดึงรอบบิลทั้งหมด
$cycles = $pdo->query("SELECT * FROM bill_cycles ORDER BY id DESC")->fetchAll();

// รอบบิลที่เลือก (ค่าเริ่มต้นคือรอบปัจจุบัน)
$cycle_id = $_GET['cycle_id'] ?? '';
if (empty($cycle_id)) {
    $currCycle = $pdo->query("SELECT id FROM bill_cycles WHERE is_current = 1 LIMIT 1")->fetch();
    if ($currCycle) {
        $cycle_id = $currCycle['id'];
    } elseif (!empty($cycles)) {
        $cycle_id = $cycles[0]['id'];
    }
}

// ดึงรายละเอียดห้องที่ค้างชำระ (หรือยังไม่ออกบิล) ในแต่ละหอพัก
$unpaidStmt = $pdo->prepare("
    SELECT d.id AS dorm_id, d.name AS dorm_name, r.room_number,
           (SELECT GROUP_CONCAT(name SEPARATOR ', ') FROM students WHERE room_id = r.id) AS student_name,
           bm.water_amt, bm.elec_amt, bm.water_fine, bm.payment_status,
           bm.water_status, bm.elec_entered
    FROM dorms d
    JOIN rooms r ON d.id = r.dorm_id
    JOIN bill_meters bm ON r.id = bm.room_id AND bm.cycle_id = :cid
    WHERE r.status = 'พร้อมใช้งาน'
      AND (bm.payment_status IS NULL OR bm.payment_status != 'confirmed')
    ORDER BY d.id ASC, r.floor ASC, r.room_number ASC
");
$unpaidStmt->execute(['cid' => $cycle_id]);
$unpaidRows = $unpaidStmt->fetchAll();

// จัดกลุ่ม unpaid ตาม dorm
$unpaidByDorm = [];
foreach ($unpaidRows as $u) {
    $did = $u['dorm_id'];
    if (!isset($unpaidByDorm[$did])) {
        $unpaidByDorm[$did] = [
            'dorm_name' => $u['dorm_name'],
            'rooms' => []
        ];
    }
    $unpaidByDorm[$did]['rooms'][] = $u;
}

// ดึงรายชื่อหอพักทั้งหมดเพื่อใช้ตอนแสดงผลให้เรียงกัน
$dormStmt = $pdo->query("SELECT id, name FROM dorms ORDER BY name ASC");
$allDorms = $dormStmt->fetchAll();

$extra_head = <<<'CSS'
<style>
.dorm-card {
    background: #fff;
    border-radius: 12px;
    box-shadow: 0 2px 12px rgba(0,0,0,0.04);
    border: 1px solid #e2e8f0;
    margin-bottom: 24px;
    overflow: hidden;
}
.dorm-header {
    background: #f8fafc;
    padding: 16px 20px;
    border-bottom: 1px solid #e2e8f0;
    font-size: 1.1rem;
    font-weight: 600;
    color: #1e293b;
    display: flex;
    justify-content: space-between;
    align-items: center;
}
.dorm-body {
    padding: 20px;
}
.room-badge {
    display: inline-flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    border-radius: 6px;
    padding: 8px 4px;
    margin: 4px;
    width: 90px;
    transition: all 0.2s ease;
    text-decoration: none;
}
.room-badge:hover {
    transform: translateY(-2px);
}
.room-badge .room-number {
    font-size: 1rem;
    font-weight: 700;
}
.room-badge .room-amount {
    font-size: 0.7rem;
    margin-top: 2px;
}

/* สีแดง: ยังไม่ส่งสลิป */
.badge-pending-slip {
    background: #fff0f2;
    border: 1px solid #fda4af;
    color: #e11d48;
    box-shadow: 0 1px 2px rgba(225, 29, 72, 0.1);
}
.badge-pending-slip:hover { background: #ffe4e6; border-color: #fb7185; }
.badge-pending-slip .room-amount { color: #be123c; }

/* สีเหลือง: รอตรวจสอบ */
.badge-pending-verify {
    background: #fffbeb;
    border: 1px solid #fcd34d;
    color: #b45309;
    box-shadow: 0 1px 2px rgba(245, 158, 11, 0.1);
}
.badge-pending-verify:hover { background: #fef3c7; border-color: #fbbf24; }
.badge-pending-verify .room-amount { color: #92400e; }

/* สีเทา: รอมิเตอร์ */
.badge-pending-meter {
    background: #f8fafc;
    border: 1px solid #cbd5e1;
    color: #475569;
    box-shadow: 0 1px 2px rgba(100, 116, 139, 0.1);
}
.badge-pending-meter:hover { background: #f1f5f9; border-color: #94a3b8; }
.badge-pending-meter .room-amount { color: #64748b; }

.legend-color-box {
    width: 14px;
    height: 14px;
    border-radius: 4px;
    display: inline-block;
    margin-right: 6px;
}
.legend-slip { background-color: #ffe4e6; border: 1px solid #fda4af; }
.legend-verify { background-color: #fef3c7; border: 1px solid #fcd34d; }
.legend-meter { background-color: #f1f5f9; border: 1px solid #cbd5e1; }

.legend-box {
    background: #fff;
    padding: 15px;
    border-radius: 8px;
    border: 1px solid #e2e8f0;
    margin-bottom: 20px;
    display: inline-flex;
    gap: 20px;
}
.legend-item {
    display: flex;
    align-items: center;
    font-size: 0.85rem;
    color: #475569;
}

@media print {
    .hide-on-print { display: none !important; }
    .dorm-card { box-shadow: none; border: 1px solid #ccc; page-break-inside: avoid; margin-bottom: 10px; }
    .dorm-header { background: #f8fafc; color: #000; border-bottom: 1px solid #ccc; padding: 10px; }
    .room-badge { border: 1px solid #ccc; color: #000; background: #fff !important; margin: 3px; }
}
</style>
CSS;

require_once 'includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h1 class="h3 mb-1" style="font-weight: 700; color: #1e293b;">ห้องที่ค้างชำระ</h1>
        <p class="text-muted mb-0">แสดงสรุปเลขห้องที่ยังไม่ได้ชำระเงินหรือรอตรวจสอบ แยกตามอาคารหอพัก</p>
    </div>
    <div>
        <button class="btn btn-primary hide-on-print" onclick="window.print()">
            <i class="bi bi-printer-fill me-2"></i>พิมพ์หน้าจอ
        </button>
    </div>
</div>

<div class="panel p-4 mb-4 hide-on-print">
    <form method="GET" class="row g-3 align-items-end">
        <div class="col-md-4">
            <label class="form-label" style="font-weight:600; color:#475569;">เลือกรอบบิล</label>
            <select name="cycle_id" class="form-select" onchange="this.form.submit()">
                <?php foreach ($cycles as $c): ?>
                    <option value="<?= htmlspecialchars($c['id']) ?>" <?= $cycle_id === $c['id'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars($c['label']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-8 text-md-end text-muted" style="font-size:0.9rem;">
            ข้อมูล ณ วันที่ <?= date('d/m/Y H:i') ?>
        </div>
    </form>
</div>

<div class="legend-box hide-on-print">
    <div class="legend-item"><span class="legend-color-box legend-meter"></span> รอมิเตอร์น้ำ/ไฟ</div>
    <div class="legend-item"><span class="legend-color-box legend-slip"></span> ยังไม่ส่งสลิป</div>
    <div class="legend-item"><span class="legend-color-box legend-verify"></span> ส่งสลิปแล้ว (รอตรวจสอบ)</div>
</div>

<div class="row">
    <?php if (empty($unpaidByDorm)): ?>
        <div class="col-12">
            <div class="alert alert-success bg-white border-success text-success">
                <i class="bi bi-check-circle-fill me-2"></i> ไม่มีห้องที่ค้างชำระในรอบบิลนี้ หรือยังไม่มีการออกบิล
            </div>
        </div>
    <?php else: ?>
        <?php foreach ($allDorms as $dorm): ?>
            <?php 
                $did = $dorm['id'];
                $dName = $dorm['name'];
                
                // ข้ามหอพักที่ไม่มีคนค้าง
                if (!isset($unpaidByDorm[$did])) {
                    continue;
                }
                
                $rooms = $unpaidByDorm[$did]['rooms'];
            ?>
            <div class="col-12 col-xl-6">
                <div class="dorm-card">
                    <div class="dorm-header">
                        <div>
                            <i class="bi bi-building me-2 text-primary"></i> <?= htmlspecialchars($dName) ?>
                        </div>
                        <span class="badge bg-danger rounded-pill"><?= count($rooms) ?> ห้อง</span>
                    </div>
                    <div class="dorm-body">
                        <?php foreach ($rooms as $r): 
                            $wAmt = (float)$r['water_amt'];
                            $eAmt = (float)$r['elec_amt'];
                            $fAmt = (float)$r['water_fine'];
                            $tot = $wAmt + $eAmt + $fAmt;
                            
                            $statusClass = 'badge-pending-slip';
                            $title = 'ยังไม่ส่งสลิป';
                            $statusText = 'ยังไม่ส่งสลิป';
                            
                            if ($r['water_status'] !== 'verified' || !$r['elec_entered']) {
                                $statusClass = 'badge-pending-meter';
                                $title = 'รอมิเตอร์น้ำ/ไฟ';
                                $statusText = 'รอมิเตอร์';
                            } elseif ($r['payment_status'] === 'pending') {
                                $statusClass = 'badge-pending-verify';
                                $title = round($tot, 2) == 0 ? 'รอตรวจสอบภาพเหตุผล (ยอด 0 บาท)' : 'รอตรวจสอบสลิป';
                                $statusText = 'รอตรวจสอบ';
                            } elseif (round($tot, 2) == 0) {
                                $statusClass = 'badge-pending-slip';
                                $title = 'ยังไม่ส่งภาพเหตุผล (ยอด 0 บาท)';
                                $statusText = 'รอภาพเหตุผล';
                            }
                            
                            $studentName = $r['student_name'] ?: 'ไม่มีข้อมูลผู้เช่า';
                        ?>
                            <div class="room-badge <?= $statusClass ?>" title="<?= htmlspecialchars($studentName) ?> - <?= $title ?>" data-bs-toggle="tooltip" data-bs-placement="top">
                                <div class="room-number">
                                    <?= htmlspecialchars($r['room_number']) ?>
                                </div>
                                <div class="room-amount"><?= $statusText ?></div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var tooltipTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'))
    var tooltipList = tooltipTriggerList.map(function (tooltipTriggerEl) {
        return new bootstrap.Tooltip(tooltipTriggerEl)
    })
});
</script>

<?php require_once 'includes/footer.php'; ?>
