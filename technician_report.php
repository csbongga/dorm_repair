<?php
require_once 'connect.php';

$page_title   = 'รายงานช่าง (Public)';

$filter_category = $_GET['category'] ?? '';
$categories_list = ['ประปา', 'ไฟฟ้า', 'ซ่อมสร้าง'];

// Fetch pending requests
// Exclude statuses that mean "completed"
$stmt = $pdo->prepare("
    SELECT 
        d.name AS dorm_name,
        r.room_number,
        rr.id AS request_id,
        rr.ticket_id,
        rr.reporter_name,
        rr.reporter_phone,
        rr.additional_details,
        rr.status,
        rr.created_at,
        (
            SELECT GROUP_CONCAT(CONCAT(rim.item_name, ' (x', ri.quantity, ')') SEPARATOR ', ')
            FROM repair_items ri
            JOIN repair_items_master rim ON ri.item_master_id = rim.id
            WHERE ri.request_id = rr.id
        ) AS items_list,
        (
            SELECT GROUP_CONCAT(image_url SEPARATOR '|')
            FROM repair_images
            WHERE request_id = rr.id
        ) AS images,
        (
            SELECT GROUP_CONCAT(DISTINCT rim.category SEPARATOR ', ')
            FROM repair_items ri
            JOIN repair_items_master rim ON ri.item_master_id = rim.id
            WHERE ri.request_id = rr.id
        ) AS categories
    FROM repair_requests rr
    JOIN rooms r ON rr.room_id = r.id
    JOIN dorms d ON r.dorm_id = d.id
    WHERE rr.status NOT IN ('เสร็จสิ้น', 'ยกเลิก', 'ปิดงาน', 'สำเร็จ')
    AND (:cat = '' OR EXISTS (
        SELECT 1 FROM repair_items ri2 
        JOIN repair_items_master rim2 ON ri2.item_master_id = rim2.id 
        WHERE ri2.request_id = rr.id AND rim2.category = :cat_filter
    ))
    ORDER BY d.name ASC, rr.created_at ASC
");
$stmt->execute([
    ':cat' => $filter_category,
    ':cat_filter' => $filter_category
]);
$requests = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Group by dorm
$dorms_data = [];
$total_pending = 0;
foreach ($requests as $row) {
    $dorms_data[$row['dorm_name']][] = $row;
    $total_pending++;
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $page_title ?></title>
    <!-- Google Font (Kanit) -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Kanit:wght@300;400;500;600&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
    <style>
        body { font-family: 'Kanit', sans-serif; background: #eef2f6; color: #1e293b; padding: 20px; max-width: 800px; margin: 0 auto; }
        * { box-sizing: border-box; }
        
        .filter-box {
            background: #fff;
            padding: 15px 20px;
            border-radius: 12px;
            margin-bottom: 25px;
            border: 1px solid #e2e8f0;
            display: flex;
            align-items: center;
            gap: 15px;
            box-shadow: 0 1px 3px rgba(0,0,0,0.05);
        }
        .filter-box select {
            padding: 8px 12px;
            border-radius: 8px;
            border: 1px solid #cbd5e1;
            font-family: inherit;
            font-size: 1rem;
            min-width: 200px;
        }
        .report-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
        }
        @media (max-width: 600px) {
            .report-header { flex-direction: column; align-items: flex-start; gap: 10px; }
            .filter-box { flex-direction: column; align-items: flex-start; }
            .filter-box select { width: 100%; }
        }
        .btn-print {
            background-color: #2563eb;
            color: white;
            border: none;
            padding: 10px 20px;
            border-radius: 8px;
            cursor: pointer;
            font-size: 1rem;
            font-weight: 500;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .btn-print:hover { background-color: #1d4ed8; }
        
        .dorm-group { margin-bottom: 40px; }
        .dorm-title {
            font-size: 1.5rem;
            font-weight: 600;
            margin-bottom: 15px;
            padding-bottom: 8px;
            border-bottom: 2px solid #cbd5e1;
            color: #1e293b;
        }
        
        .repair-card {
            background: #fff;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 20px;
            margin-bottom: 20px;
            box-shadow: 0 1px 3px rgba(0,0,0,0.05);
        }
        .repair-header {
            display: flex;
            justify-content: space-between;
            margin-bottom: 12px;
            align-items: flex-start;
        }
        .room-badge {
            background: #3b82f6;
            color: white;
            padding: 4px 12px;
            border-radius: 20px;
            font-size: 1.1rem;
            font-weight: 600;
        }
        .status-badge {
            background: #fef3c7;
            color: #d97706;
            padding: 4px 12px;
            border-radius: 20px;
            font-size: 0.9rem;
            font-weight: 600;
        }
        
        .repair-details p {
            margin: 4px 0;
            font-size: 0.95rem;
            color: #475569;
        }
        .repair-details strong { color: #1e293b; }
        
        .image-gallery {
            margin-top: 15px;
            display: flex;
            gap: 15px;
            flex-wrap: wrap;
        }
        .image-gallery img {
            width: 100%;
            max-width: 400px;
            border-radius: 8px;
            border: 1px solid #e2e8f0;
            object-fit: contain;
        }
        .no-image {
            color: #94a3b8;
            font-style: italic;
            margin-top: 10px;
        }
        
        /* Print Styles */
        @media print {
            @page { size: A4; margin: 15mm; }
            body { background: white; color: black; padding: 0; margin: 0; }
            .btn-print, .filter-box { display: none !important; }
            .dorm-group { margin-bottom: 30px; }
            .dorm-group:not(:first-child) { page-break-before: always; break-before: page; }
            .repair-card { page-break-inside: avoid; break-inside: avoid; border: 1px solid #ccc; box-shadow: none; }
            .room-badge { background: transparent !important; color: black !important; border: 2px solid black !important; }
            .image-gallery img { max-width: 300px; page-break-inside: avoid; break-inside: avoid; }
        }
    </style>
</head>
<body>

<div class="report-header">
    <div>
        <h2 style="margin: 0; color: #1e293b;">รายงานช่าง (งานแจ้งซ่อมค้าง)</h2>
        <p style="margin: 5px 0 0 0; color: #64748b;">
            ออกรายงานวันที่ <?= date('d/m/Y H:i') ?> | จำนวนงานค้างทั้งหมด: <strong><?= $total_pending ?></strong> งาน
            <?php if($filter_category): ?> | กรองเฉพาะ: <strong><?= htmlspecialchars($filter_category) ?></strong><?php endif; ?>
        </p>
    </div>
    <button onclick="window.print()" class="btn-print">
        <i class="bi bi-printer-fill"></i> พิมพ์ / บันทึก PDF
    </button>
</div>

<div class="filter-box">
    <label for="category_filter" style="font-weight: 600; color: #475569;">แยกตามประเภทงานซ่อม:</label>
    <form method="GET" action="" style="display: flex; flex-grow: 1;">
        <select name="category" id="category_filter" onchange="this.form.submit()">
            <option value="">-- ทั้งหมด --</option>
            <?php foreach($categories_list as $c): ?>
                <option value="<?= htmlspecialchars($c) ?>" <?= $filter_category === $c ? 'selected' : '' ?>><?= htmlspecialchars($c) ?></option>
            <?php endforeach; ?>
        </select>
    </form>
</div>

<?php if (empty($dorms_data)): ?>
    <div style="text-align: center; padding: 40px; background: white; border-radius: 12px; color: #64748b;">
        <i class="bi bi-check-circle" style="font-size: 3rem; color: #10b981;"></i>
        <p style="margin-top: 15px; font-size: 1.2rem;">ไม่มีงานแจ้งซ่อมค้างในระบบ</p>
    </div>
<?php else: ?>

    <?php foreach ($dorms_data as $dorm_name => $reqs): ?>
        <div class="dorm-group">
            <h3 class="dorm-title">
                <?= htmlspecialchars($dorm_name) ?> 
                <span style="font-size: 1rem; color: #64748b; font-weight: normal;">(<?= count($reqs) ?> งาน)</span>
            </h3>
            
            <?php foreach ($reqs as $req): ?>
                <div class="repair-card">
                    <div class="repair-header">
                        <div class="room-badge">ห้อง <?= htmlspecialchars($req['room_number']) ?></div>
                        <div style="display: flex; gap: 8px;">
                            <?php if(!empty($req['categories'])): ?>
                                <span class="status-badge" style="background: #e0e7ff; color: #4338ca;"><i class="bi bi-tags-fill"></i> <?= htmlspecialchars($req['categories']) ?></span>
                            <?php endif; ?>
                            <div class="status-badge"><?= htmlspecialchars($req['status']) ?></div>
                        </div>
                    </div>
                    
                    <div class="repair-details">
                        <p><strong>วันที่แจ้ง:</strong> <?= date('d/m/Y H:i', strtotime($req['created_at'])) ?></p>
                        <p><strong>ผู้แจ้ง:</strong> <?= htmlspecialchars($req['reporter_name']) ?> <?php if($req['reporter_phone']) echo "- " . htmlspecialchars($req['reporter_phone']); ?></p>
                        <p><strong>รายการที่แจ้ง:</strong> <?= htmlspecialchars($req['items_list'] ?: '-') ?></p>
                        <?php if(!empty($req['additional_details'])): ?>
                            <p><strong>รายละเอียดเพิ่มเติม:</strong> <?= nl2br(htmlspecialchars($req['additional_details'])) ?></p>
                        <?php endif; ?>
                    </div>
                    
                    <div class="image-gallery">
                        <?php 
                        if (!empty($req['images'])): 
                            $img_array = explode('|', $req['images']);
                            foreach($img_array as $img_url):
                        ?>
                            <!-- รูปภาพปรับพาธเพราะไฟล์นี้อยู่ root -->
                            <img src="<?= htmlspecialchars(trim($img_url)) ?>" alt="Repair Image">
                        <?php 
                            endforeach; 
                        else: 
                        ?>
                            <div class="no-image"><i class="bi bi-image-alt"></i> ไม่มีรูปภาพประกอบ</div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endforeach; ?>

<?php endif; ?>

</body>
</html>
