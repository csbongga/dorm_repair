<?php
require_once 'includes/auth_check.php';
require_once '../connect.php';

$page_title   = 'สรุปค่าน้ำค่าไฟรายหอพัก';
$current_page = 'report_bills_floor';

// ดึงหอพักทั้งหมด
$dorms = $pdo->query("SELECT * FROM dorms ORDER BY name ASC")->fetchAll();
$dorm_id = $_GET['dorm_id'] ?? '';
if (empty($dorm_id)) {
    $dorm_id = 'all';
}

// ดึงรอบบิลทั้งหมด
$cycles = $pdo->query("SELECT * FROM bill_cycles ORDER BY id DESC")->fetchAll();
$cycle_id = $_GET['cycle_id'] ?? '';
if (empty($cycle_id)) {
    $currCycle = $pdo->query("SELECT id FROM bill_cycles WHERE is_current = 1 LIMIT 1")->fetch();
    if ($currCycle) {
        $cycle_id = $currCycle['id'];
    } elseif (!empty($cycles)) {
        $cycle_id = $cycles[0]['id'];
    }
}

$target_dorms = [];
if ($dorm_id === 'all') {
    $target_dorms = $dorms;
} elseif ($dorm_id) {
    $target_dorms = array_filter($dorms, function($d) use ($dorm_id) { return $d['id'] == $dorm_id; });
}

$dormData = [];
$unpaidByFloor = [];

if (!empty($target_dorms) && $cycle_id) {
    foreach ($target_dorms as $d) {
        $did = $d['id'];
        
        // 1. ดึงสรุปแต่ละชั้น
        $summaryStmt = $pdo->prepare("
            SELECT r.floor,
                   COUNT(r.id) AS total_rooms,
                   SUM(CASE WHEN bm.id IS NOT NULL THEN 1 ELSE 0 END) AS billed_rooms,
                   SUM(CASE WHEN bm.payment_status = 'confirmed' THEN 1 ELSE 0 END) AS paid_rooms,
                   SUM(bm.water_amt) AS total_water,
                   SUM(bm.elec_amt) AS total_elec,
                   SUM(bm.water_fine) AS total_fine
            FROM rooms r
            LEFT JOIN bill_meters bm ON r.id = bm.room_id AND bm.cycle_id = :cid
            WHERE r.dorm_id = :did AND r.status = 'พร้อมใช้งาน'
            GROUP BY r.floor
            ORDER BY r.floor ASC
        ");
        $summaryStmt->execute(['cid' => $cycle_id, 'did' => $did]);
        $summaries = $summaryStmt->fetchAll();

        // 2. ดึงรายละเอียดห้องที่ค้างชำระ
        $unpaidStmt = $pdo->prepare("
            SELECT r.floor, r.room_number, r.dorm_id,
                   (SELECT GROUP_CONCAT(name SEPARATOR ', ') FROM students WHERE room_id = r.id) AS student_name,
                   (SELECT GROUP_CONCAT(phone SEPARATOR ', ') FROM students WHERE room_id = r.id) AS student_phone,
                   bm.water_amt, bm.elec_amt, bm.water_fine, bm.payment_status,
                   bm.water_status, bm.elec_entered
            FROM rooms r
            JOIN bill_meters bm ON r.id = bm.room_id AND bm.cycle_id = :cid
            WHERE r.dorm_id = :did
              AND r.status = 'พร้อมใช้งาน'
              AND (bm.payment_status IS NULL OR bm.payment_status != 'confirmed')
              AND EXISTS (SELECT 1 FROM students s WHERE s.room_id = r.id)
            ORDER BY r.floor ASC, r.room_number ASC
        ");
        $unpaidStmt->execute(['cid' => $cycle_id, 'did' => $did]);
        $unpaidRows = $unpaidStmt->fetchAll();

        foreach ($unpaidRows as $u) {
            $key = $did . '_' . $u['floor'];
            if (!isset($unpaidByFloor[$key])) $unpaidByFloor[$key] = [];
            $unpaidByFloor[$key][] = $u;
        }
        
        if (!empty($summaries)) {
            $dormData[] = [
                'dorm' => $d,
                'summaries' => $summaries
            ];
        }
    }
}

$extra_head = <<<'CSS'
<style>
.summary-card {
    background: #fff; border-radius: 12px;
    box-shadow: 0 2px 12px rgba(0,0,0,0.04);
    border: 1px solid #e2e8f0;
    margin-bottom: 24px;
    overflow: hidden;
}
.summary-header {
    background: #f8fafc; padding: 16px 20px;
    border-bottom: 1px solid #e2e8f0;
    display: flex; justify-content: space-between; align-items: center;
}
.summary-title { font-size: 1.1rem; font-weight: 600; color: #1e293b; }
.progress-bar-bg {
    width: 150px; height: 8px; background: #e2e8f0;
    border-radius: 4px; overflow: hidden; display: inline-block;
    vertical-align: middle; margin-right: 8px;
}
.progress-bar-fill {
    height: 100%; background: #10b981;
}
.table-summary th {
    background: #f8fafc; color: #64748b; font-weight: 600; font-size: 0.85rem;
    padding: 12px 16px; border-bottom: 2px solid #e2e8f0;
}
.table-summary td {
    padding: 14px 16px; vertical-align: middle; border-bottom: 1px solid #e2e8f0;
}
.btn-unpaid {
    background: #fff0f2; color: #e11d48; border: 1px solid #fda4af;
    padding: 6px 12px; border-radius: 6px; font-size: 0.85rem;
    cursor: pointer; transition: all 0.2s;
}
.btn-unpaid:hover { background: #ffe4e6; border-color: #fb7185; }
.btn-unpaid.all-paid {
    background: #f0fdf4; color: #16a34a; border-color: #bbf7d0; cursor: default;
}

/* Modal */
.modal-content { border-radius: 12px; border: none; box-shadow: 0 10px 25px rgba(0,0,0,0.1); }
.modal-header { border-bottom: 1px solid #f1f5f9; padding: 20px 24px; }
.modal-body { padding: 0; }
.unpaid-list { margin: 0; padding: 0; list-style: none; }
.unpaid-item {
    display: flex; justify-content: space-between; align-items: center;
    padding: 16px 24px; border-bottom: 1px solid #f1f5f9;
}
.unpaid-item:last-child { border-bottom: none; }
.unpaid-room { font-size: 1.05rem; font-weight: 600; color: #334155; }
.unpaid-name { font-size: 0.85rem; color: #64748b; }
.unpaid-amt { font-size: 1rem; font-weight: 600; color: #e11d48; }
.unpaid-status { font-size: 0.8rem; background: #f1f5f9; padding: 4px 8px; border-radius: 4px; color: #475569; }

.show-on-print { display: none; }

/* Print Settings */
@media print {
    @page { size: portrait; margin: 2.5cm 1cm 1cm 1cm; } /* เพิ่มระยะด้านบนเป็น 2.5cm สำหรับเย็บมุม */
    
    /* Hide unnecessary elements */
    .sidebar, .topbar, .hide-on-print, .form-filter, .btn-unpaid, .alert { display: none !important; }
    .show-on-print { display: inline !important; }
    
    /* Adjust layout for print */
    .main-wrapper { margin-left: 0 !important; }
    .main-content { padding: 0 !important; }
    
    /* Hide specific table columns and graphics */
    .col-unpaid, .col-status { display: none !important; }
    .progress-bar-bg { display: none !important; }
    
    /* Simplify card look for printing */
    .summary-card {
        box-shadow: none !important;
        border: none !important;
        margin-bottom: 20px !important;
        page-break-inside: avoid;
        break-inside: avoid;
    }
    .table-summary th, .table-summary td {
        padding: 8px !important;
        font-size: 0.85rem !important;
    }
    .summary-header {
        background: none !important;
        border-bottom: 2px solid #1e293b !important;
        padding: 8px 0 !important;
    }
    .summary-title { font-size: 1.2rem !important; }
}
</style>
CSS;

require_once 'includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h1 class="h3 mb-1" style="font-weight: 700; color: #1e293b;">สรุปค่าน้ำค่าไฟรายหอพัก</h1>
        <p class="text-muted mb-0">รายงานยอดค่าน้ำค่าไฟแยกตามชั้นของหอพัก</p>
    </div>
    <button class="btn btn-primary hide-on-print" onclick="window.print()">
        <i class="bi bi-printer-fill me-2"></i>พิมพ์รายงาน
    </button>
</div>

<div class="summary-card p-4 mb-4 form-filter hide-on-print">
    <form method="GET" class="row g-3 align-items-end">
        <div class="col-md-4">
            <label class="form-label" style="font-weight:600; color:#475569;">เลือกหอพัก</label>
            <select name="dorm_id" class="form-select" onchange="this.form.submit()">
                <option value="all" <?= $dorm_id === 'all' ? 'selected' : '' ?>>ทั้งหมด</option>
                <?php foreach ($dorms as $d): ?>
                    <option value="<?= htmlspecialchars($d['id']) ?>" <?= $dorm_id == $d['id'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars($d['name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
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
        <div class="col-md-4 text-md-end text-muted align-self-center" style="font-size:0.9rem;">
            ข้อมูล ณ วันที่ <?= date('d/m/Y H:i') ?>
        </div>
    </form>
</div>

<?php if (empty($dormData)): ?>
    <div class="alert alert-info bg-white border-info text-info hide-on-print">
        <i class="bi bi-info-circle me-2"></i> ไม่พบข้อมูลบิลในหอพักนี้สำหรับรอบบิลที่เลือก
    </div>
<?php else: ?>

    <?php foreach ($dormData as $data): ?>
    <div class="summary-card">
        <div class="summary-header">
            <div class="summary-title"><i class="bi bi-building me-2 text-primary hide-on-print"></i><?= htmlspecialchars($data['dorm']['name']) ?></div>
        </div>
        <div class="table-responsive">
            <table class="table table-borderless table-summary mb-0">
                <thead>
                    <tr>
                        <th>ชั้น</th>
                        <th class="text-end">ค่าน้ำรวม</th>
                        <th class="text-end">ค่าไฟรวม</th>
                        <th class="text-end" style="color:#334155;">รวม (ปกติ)</th>
                        <th class="text-end hide-on-print">ค่าปรับ</th>
                        <th class="text-end hide-on-print" style="color:#16a34a;">รวม (สุทธิ)</th>
                        <th class="col-status">สถานะการชำระเงิน</th>
                        <th class="text-center col-unpaid">ค้างชำระ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php 
                    $gtWater = 0; $gtElec = 0; $gtFine = 0; $gtNormal = 0; $gtTotal = 0;
                    foreach ($data['summaries'] as $s): 
                        $wAmt = (float)$s['total_water'];
                        $eAmt = (float)$s['total_elec'];
                        $fAmt = (float)$s['total_fine'];
                        $totNormal = $wAmt + $eAmt;
                        $tot  = $totNormal + $fAmt;
                        $rooms = (int)$s['billed_rooms'];
                        $paid  = (int)$s['paid_rooms'];
                        $pct   = $rooms > 0 ? ($paid / $rooms) * 100 : 0;
                        
                        $gtWater += $wAmt; $gtElec += $eAmt; $gtFine += $fAmt; 
                        $gtNormal += $totNormal; $gtTotal += $tot;
                    ?>
                    <tr>
                        <td>
                            <div style="font-weight:600; color:#1e293b;">
                                ชั้น <?= htmlspecialchars($s['floor']) ?>
                                <span class="show-on-print" style="font-weight:normal; font-size:0.85rem; color:#64748b;"> / <?= $rooms ?> ห้อง</span>
                            </div>
                            <div class="hide-on-print" style="font-size:0.8rem; color:#64748b;">ออกบิลแล้ว <?= $rooms ?> ห้อง</div>
                        </td>
                        <td class="text-end"><?= number_format($wAmt, 2) ?></td>
                        <td class="text-end"><?= number_format($eAmt, 2) ?></td>
                        <td class="text-end" style="font-weight:600; color:#334155;"><?= number_format($totNormal, 2) ?></td>
                        <td class="text-end text-danger hide-on-print"><?= $fAmt > 0 ? number_format($fAmt, 2) : '-' ?></td>
                        <td class="text-end hide-on-print" style="font-weight:700; color:#16a34a;"><?= number_format($tot, 2) ?></td>
                        <td class="col-status">
                            <div class="progress-bar-bg">
                                <div class="progress-bar-fill" style="width: <?= $pct ?>%;"></div>
                            </div>
                            <span style="font-size:0.85rem; color:#475569;"><?= $paid ?>/<?= $rooms ?> ห้อง</span>
                        </td>
                        <td class="text-center col-unpaid">
                            <?php if ($paid >= $rooms && $rooms > 0): ?>
                                <button class="btn-unpaid all-paid" disabled><i class="bi bi-check-circle-fill"></i> ชำระครบถ้วน</button>
                            <?php elseif ($rooms === 0): ?>
                                <span class="text-muted" style="font-size:0.85rem;">ยังไม่มีบิล</span>
                            <?php else: ?>
                                <button class="btn-unpaid" onclick="showUnpaid(<?= $data['dorm']['id'] ?>, <?= $s['floor'] ?>, '<?= htmlspecialchars(addslashes($data['dorm']['name'])) ?>')">
                                    ดูห้องค้าง (<?= $rooms - $paid ?>)
                                </button>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot style="background: #f8fafc; border-top: 2px solid #e2e8f0; font-weight: 700; color: #1e293b;">
                    <tr>
                        <td class="text-end py-3">รวมทั้งหมด (<?= htmlspecialchars($data['dorm']['name']) ?>)</td>
                        <td class="text-end py-3 text-primary"><?= number_format($gtWater, 2) ?></td>
                        <td class="text-end py-3 text-warning"><?= number_format($gtElec, 2) ?></td>
                        <td class="text-end py-3" style="font-weight:600; color:#334155;"><?= number_format($gtNormal, 2) ?></td>
                        <td class="text-end py-3 text-danger hide-on-print"><?= number_format($gtFine, 2) ?></td>
                        <td class="text-end py-3 text-success fs-5 hide-on-print"><?= number_format($gtTotal, 2) ?></td>
                        <td class="col-status"></td>
                        <td class="col-unpaid"></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>
    <?php endforeach; ?>

<?php endif; ?>

<!-- Unpaid Modal -->
<div class="modal fade" id="unpaidModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header d-flex justify-content-between align-items-center">
        <div>
            <h5 class="modal-title mb-0" style="font-weight:700;">รายละเอียดห้องค้างชำระ</h5>
            <div id="modalFloorInfo" style="font-size:0.85rem; color:#64748b; margin-top:2px;"></div>
        </div>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body p-0">
        <div class="table-responsive">
            <table class="table table-hover table-bordered mb-0" style="font-size:0.9rem;">
                <thead style="background:#f8fafc; color:#475569;">
                    <tr>
                        <th class="py-3 px-3" onclick="sortUnpaid('room_number')" style="cursor:pointer; user-select:none;">ห้อง / ผู้เช่า <span class="sort-icon ms-1" id="sort-icon-room_number"></span></th>
                        <th class="text-end py-3 px-3" onclick="sortUnpaid('water')" style="cursor:pointer; user-select:none;">ค่าน้ำ <span class="sort-icon ms-1" id="sort-icon-water"></span></th>
                        <th class="text-end py-3 px-3" onclick="sortUnpaid('elec')" style="cursor:pointer; user-select:none;">ค่าไฟ <span class="sort-icon ms-1" id="sort-icon-elec"></span></th>
                        <th class="text-end py-3 px-3 hide-on-print" onclick="sortUnpaid('fine')" style="cursor:pointer; user-select:none;">ค่าปรับ <span class="sort-icon ms-1" id="sort-icon-fine"></span></th>
                        <th class="text-end py-3 px-3" onclick="sortUnpaid('total')" style="cursor:pointer; user-select:none;">ยอดรวม <span class="sort-icon ms-1" id="sort-icon-total"></span></th>
                        <th class="text-center py-3 px-3" onclick="sortUnpaid('status')" style="cursor:pointer; user-select:none;">สถานะ <span class="sort-icon ms-1" id="sort-icon-status"></span></th>
                    </tr>
                </thead>
                <tbody id="unpaidList">
                    <!-- Render via JS -->
                </tbody>
            </table>
        </div>
      </div>
    </div>
  </div>
</div>

<script>
const unpaidData = <?= json_encode($unpaidByFloor) ?>;
let modal;
let currentFloor = null;
let currentDormId = null;
let sortCol = 'room_number';
let sortDesc = false;

document.addEventListener('DOMContentLoaded', function() {
    modal = new bootstrap.Modal(document.getElementById('unpaidModal'));
});

function sortUnpaid(col) {
    if (sortCol === col) {
        sortDesc = !sortDesc;
    } else {
        sortCol = col;
        sortDesc = false;
    }
    renderUnpaidList();
}

function showUnpaid(dormId, floor, dormName) {
    currentDormId = dormId;
    currentFloor = floor;
    document.getElementById('modalFloorInfo').textContent = dormName + ' - ชั้น ' + floor;
    sortCol = 'room_number'; // reset default sort
    sortDesc = false;
    renderUnpaidList();
    modal.show();
}

function renderUnpaidList() {
    const list = document.getElementById('unpaidList');
    list.innerHTML = '';
    
    // Update sort icons
    document.querySelectorAll('.sort-icon').forEach(el => el.innerHTML = '');
    const iconEl = document.getElementById('sort-icon-' + sortCol);
    if (iconEl) {
        iconEl.innerHTML = sortDesc ? '<i class="bi bi-arrow-down-short"></i>' : '<i class="bi bi-arrow-up-short"></i>';
    }

    const key = currentDormId + '_' + currentFloor;
    let rooms = unpaidData[key] ? [...unpaidData[key]] : [];
    if (rooms.length === 0) {
        list.innerHTML = '<tr><td colspan="6" class="p-4 text-center text-muted">ชำระครบทุกห้องแล้ว</td></tr>';
        return;
    }
    
    // Sort array
    rooms.sort((a, b) => {
        let valA, valB;
        switch(sortCol) {
            case 'room_number': valA = a.room_number; valB = b.room_number; break;
            case 'water': valA = parseFloat(a.water_amt) || 0; valB = parseFloat(b.water_amt) || 0; break;
            case 'elec': valA = parseFloat(a.elec_amt) || 0; valB = parseFloat(b.elec_amt) || 0; break;
            case 'fine': valA = parseFloat(a.water_fine) || 0; valB = parseFloat(b.water_fine) || 0; break;
            case 'total':
                valA = (parseFloat(a.water_amt)||0) + (parseFloat(a.elec_amt)||0) + (parseFloat(a.water_fine)||0);
                valB = (parseFloat(b.water_amt)||0) + (parseFloat(b.elec_amt)||0) + (parseFloat(b.water_fine)||0);
                break;
            case 'status':
                valA = a.payment_status || ''; valB = b.payment_status || ''; break;
        }
        
        if (valA < valB) return sortDesc ? 1 : -1;
        if (valA > valB) return sortDesc ? -1 : 1;
        return 0;
    });

    let html = '';
    rooms.forEach(r => {
        const wAmt = parseFloat(r.water_amt) || 0;
        const eAmt = parseFloat(r.elec_amt) || 0;
        const fAmt = parseFloat(r.water_fine) || 0;
        const tot = wAmt + eAmt + fAmt;
        
        const isWaterReady = (r.water_status === 'verified' && r.water_amt !== null);
        const isElecReady  = (Number(r.elec_entered) === 1 && r.elec_amt !== null);

        let statusText = '';
        let statusBadge = '';
        if (!isWaterReady || !isElecReady) {
            statusText = 'รอมิเตอร์';
            statusBadge = 'bg-secondary';
        } else if (!r.payment_status) {
            statusText = tot === 0 ? 'ยังไม่ส่งภาพเหตุผล' : 'ยังไม่ส่งสลิป';
            statusBadge = 'bg-danger';
        } else if (r.payment_status === 'pending') {
            statusText = 'รอตรวจสอบ';
            statusBadge = 'bg-warning text-dark';
        } else {
            statusText = r.payment_status;
            statusBadge = 'bg-primary';
        }
        
        const p = r.student_phone ? `<br><small class="text-muted"><i class="bi bi-telephone"></i> ${escapeHtml(r.student_phone)}</small>` : '';
        const name = r.student_name ? escapeHtml(r.student_name) + p : '<em class="text-muted">ไม่มีข้อมูลผู้เช่า</em>';
        
        const waterDisp = !isWaterReady ? '<span class="text-danger" style="font-weight:600;">รอมิเตอร์</span>' : wAmt.toLocaleString('th-TH', {minimumFractionDigits:2});
        const elecDisp = !isElecReady ? '<span class="text-danger" style="font-weight:600;">รอมิเตอร์</span>' : eAmt.toLocaleString('th-TH', {minimumFractionDigits:2});
        const fineDisp = fAmt === 0 ? '-' : fAmt.toLocaleString('th-TH', {minimumFractionDigits:2});
        const totDisp = tot > 0 ? tot.toLocaleString('th-TH', {minimumFractionDigits:2}) : '0.00';
        
        html += `
        <tr>
            <td class="px-3 py-2">
                <div style="font-weight:600; color:#1e293b;">ห้อง ${escapeHtml(r.room_number)}</div>
                <div style="font-size:0.8rem;">${name}</div>
            </td>
            <td class="text-end px-3 py-2 align-middle">${waterDisp}</td>
            <td class="text-end px-3 py-2 align-middle">${elecDisp}</td>
            <td class="text-end px-3 py-2 align-middle text-danger hide-on-print">${fineDisp}</td>
            <td class="text-end px-3 py-2 align-middle" style="font-weight:700; color:#e11d48;">${totDisp}</td>
            <td class="text-center px-3 py-2 align-middle">
                <span class="badge ${statusBadge}">${escapeHtml(statusText)}</span>
            </td>
        </tr>`;
    });
    list.innerHTML = html;
}

function escapeHtml(str) {
    return String(str).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}
</script>

<?php require_once 'includes/footer.php'; ?>
