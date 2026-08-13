<?php
require_once 'connect.php';

$ticket_id = $_GET['ticket_id'] ?? '';

if (empty($ticket_id)) {
    die("ไม่พบรหัสใบงาน");
}

// 1. ดึงข้อมูลหลัก (แจ้งซ่อม + นักศึกษา + หอพัก + ห้อง)
$stmt = $pdo->prepare("
    SELECT r.*, rm.room_number, d.name AS dorm_name
    FROM repair_requests r
    LEFT JOIN rooms rm ON r.room_id = rm.id
    LEFT JOIN dorms d ON rm.dorm_id = d.id
    WHERE r.ticket_id = ?
");
$stmt->execute([$ticket_id]);
$request = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$request) {
    die("ไม่พบข้อมูลใบงานนี้ในระบบ");
}

// 2. ดึงรายการอุปกรณ์
$stmtItems = $pdo->prepare("
    SELECT i.quantity, m.item_name, m.category
    FROM repair_items i
    JOIN repair_items_master m ON i.item_master_id = m.id
    WHERE i.request_id = ?
");
$stmtItems->execute([$request['id']]);
$items = $stmtItems->fetchAll(PDO::FETCH_ASSOC);

// หาหมวดหมู่ที่มีในรายการซ่อม
$categories_present = [];
$total_items = 0;
foreach ($items as $item) {
    $total_items += $item['quantity'];
    if (!in_array($item['category'], $categories_present)) {
        $categories_present[] = $item['category'];
    }
}

// 3. ดึงรูปภาพทั้งหมด
$stmtImages = $pdo->prepare("
    SELECT image_url
    FROM repair_images
    WHERE request_id = ?
");
$stmtImages->execute([$request['id']]);
$images = $stmtImages->fetchAll(PDO::FETCH_ASSOC);

// Map categories to styles
$cat_styles = [
    'ประปา' => ['icon' => 'fa-solid fa-droplet', 'bg' => '#e0f2fe', 'color' => '#3b82f6'],
    'ไฟฟ้า' => ['icon' => 'fa-solid fa-bolt', 'bg' => '#fef3c7', 'color' => '#d97706'],
    'ซ่อมสร้าง' => ['icon' => 'fa-solid fa-hammer', 'bg' => '#f3e8ff', 'color' => '#9333ea'],
];
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>รายละเอียดแจ้งซ่อม <?= htmlspecialchars($ticket_id) ?></title>
    <!-- Google Fonts -->
    <link href="https://fonts.googleapis.com/css2?family=Kanit:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <!-- FontAwesome -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root {
            --bg-body: #f4f7f6;
            --bg-card: #ffffff;
            --bg-inner: #f8fafc;
            --text-dark: #1e293b;
            --text-gray: #64748b;
            --text-light: #94a3b8;
            --green: #10b981;
            --green-bg: #d1fae5;
            --orange: #f59e0b;
        }
        body {
            font-family: 'Kanit', sans-serif;
            background-color: var(--bg-body);
            margin: 0;
            padding: 15px; /* Padding for full-screen feel on mobile */
            color: var(--text-dark);
            min-height: 100vh;
            box-sizing: border-box;
            display: flex;
            justify-content: center;
        }
        .container {
            width: 100%;
            max-width: 500px; /* Mobile width */
            display: flex;
            flex-direction: column;
        }
        .main-card {
            background-color: var(--bg-card);
            border-radius: 20px;
            box-shadow: 0 4px 20px rgba(0,0,0,0.05);
            padding: 24px;
            display: flex;
            flex-direction: column;
        }
        
        /* Header Area */
        .header-top {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            margin-bottom: 12px;
        }
        .room-title {
            font-size: 1.8rem;
            font-weight: 700;
            color: var(--text-dark);
            margin: 0 0 4px 0;
            line-height: 1.1;
        }
        .dorm-title {
            font-size: 1.1rem;
            color: var(--text-gray);
            margin: 0;
            font-weight: 400;
        }
        .waiting-box {
            text-align: right;
        }
        .waiting-count {
            font-size: 2.2rem;
            font-weight: 700;
            color: var(--orange);
            line-height: 1;
        }
        .waiting-text {
            font-size: 0.85rem;
            color: var(--text-light);
            font-weight: 500;
            margin-top: 2px;
        }
        
        /* Category Badges */
        .cat-badges {
            display: flex;
            gap: 8px;
            margin-bottom: 24px;
            flex-wrap: wrap;
        }
        .cat-badge {
            padding: 4px 12px;
            border-radius: 20px;
            font-size: 0.9rem;
            font-weight: 500;
            display: flex;
            align-items: center;
            gap: 6px;
        }
        
        /* Inner Card */
        .inner-card {
            background-color: var(--bg-inner);
            border-radius: 16px;
            padding: 20px;
            display: flex;
            flex-direction: column;
            border: 1px solid #e2e8f0;
            margin-bottom: 20px;
        }
        .inner-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 10px;
        }
        .ticket-id {
            color: var(--green);
            font-weight: 700;
            font-size: 1.05rem;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .date-text {
            color: var(--text-light);
            font-size: 0.9rem;
            font-weight: 500;
        }
        
        /* Reporter Info (New Addition) */
        .reporter-info {
            color: var(--text-gray);
            font-size: 0.9rem;
            margin-bottom: 16px;
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .reporter-info a {
            color: var(--text-gray);
            text-decoration: none;
            font-weight: 500;
        }
        .reporter-info a:hover {
            color: var(--green);
        }
        
        /* Details Box */
        .desc-box {
            border-left: 3px solid #cbd5e1;
            padding-left: 12px;
            color: var(--text-gray);
            font-size: 0.95rem;
            margin-bottom: 20px;
            line-height: 1.5;
        }
        
        /* Thumbnails */
        .img-thumbnails {
            display: flex;
            gap: 12px;
            margin-bottom: 24px;
            overflow-x: auto;
            padding-bottom: 4px;
        }
        .img-thumbnails img {
            width: 70px;
            height: 70px;
            object-fit: cover;
            border-radius: 12px;
            border: 1px solid #e2e8f0;
            cursor: pointer;
            box-shadow: 0 2px 4px rgba(0,0,0,0.05);
        }
        
        /* Items List */
        .item-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 12px 0;
            /* No border bottom to match image */
        }
        .item-name {
            display: flex;
            align-items: center;
            gap: 14px;
            font-size: 1rem;
            font-weight: 600;
            color: var(--text-dark);
        }
        .item-icon {
            font-size: 1.2rem;
            width: 24px;
            text-align: center;
        }
        .item-qty {
            background-color: var(--green-bg);
            color: var(--green);
            padding: 3px 10px;
            border-radius: 6px;
            font-size: 0.9rem;
            font-weight: 700;
        }
        
        /* Modal for Image viewing */
        .modal {
            display: none;
            position: fixed;
            z-index: 1000;
            left: 0;
            top: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0,0,0,0.85);
            justify-content: center;
            align-items: center;
        }
        .modal.show { display: flex; }
        .modal img {
            max-width: 90%;
            max-height: 90vh;
            border-radius: 12px;
        }
        .close-btn {
            position: absolute;
            top: 20px;
            right: 25px;
            color: white;
            font-size: 35px;
            cursor: pointer;
        }
        
        /* Custom Scrollbar for inner card */
        .inner-card::-webkit-scrollbar {
            width: 4px;
        }
        .inner-card::-webkit-scrollbar-thumb {
            background-color: #cbd5e1;
            border-radius: 4px;
        }
    </style>
</head>
<body>

<div class="container">
    <div class="main-card">
        <!-- Header -->
        <div class="header-top">
            <div>
                <h1 class="room-title">
                    ห้อง <?= htmlspecialchars($request['room_number']) ?> 
                    <span style="font-size: 1.2rem; color: var(--text-gray); font-weight: 500; margin-left: 8px;"><?= htmlspecialchars($request['dorm_name']) ?></span>
                </h1>
            </div>

        </div>
        
        <!-- Category Badges -->
        <div class="cat-badges">
            <?php foreach($categories_present as $cat): 
                $style = $cat_styles[$cat] ?? ['icon' => 'fa-solid fa-wrench', 'bg' => '#f1f5f9', 'color' => '#64748b'];
            ?>
            <div class="cat-badge" style="background-color: <?= $style['bg'] ?>; color: <?= $style['color'] ?>;">
                <i class="<?= $style['icon'] ?>"></i> <?= htmlspecialchars($cat) ?>
            </div>
            <?php endforeach; ?>
        </div>

        <!-- Inner Card Content -->
        <div class="inner-card">
            <!-- Inner Header (Reporter Name and Date) -->
            <div class="inner-header">
                <div style="color: var(--text-dark); font-weight: 600; font-size: 1.05rem;">
                    <i class="fa-solid fa-user" style="color: var(--text-light); margin-right:6px;"></i> <?= htmlspecialchars($request['reporter_name']) ?>
                </div>

            </div>
            
            <!-- Reporter Phone -->
            <div style="margin-bottom: 16px; font-size: 0.95rem;">
                <?php if ($request['reporter_phone']): ?>
                    <a href="tel:<?= htmlspecialchars($request['reporter_phone']) ?>" style="color: var(--text-gray); text-decoration: none;"><i class="fa-solid fa-phone" style="color: var(--text-light); margin-right:6px;"></i> <?= htmlspecialchars($request['reporter_phone']) ?></a>
                <?php else: ?>
                    <span style="color: var(--text-light);"><i class="fa-solid fa-phone" style="margin-right:6px;"></i> ไม่มีเบอร์โทร</span>
                <?php endif; ?>
            </div>

            <!-- Details -->
            <?php if (!empty($request['additional_details'])): ?>
            <div class="desc-box">
                <?= nl2br(htmlspecialchars($request['additional_details'])) ?>
            </div>
            <?php endif; ?>

            <!-- Thumbnails -->
            <?php if (!empty($images)): ?>
            <div class="img-thumbnails">
                <?php foreach ($images as $img): ?>
                <img src="<?= htmlspecialchars($img['image_url']) ?>" alt="Repair Image" onclick="openModal(this.src)">
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

        </div> <!-- End of inner card -->

        <!-- Items List -->
        <div>
            <?php foreach ($items as $item): 
                $style = $cat_styles[$item['category']] ?? ['icon' => 'fa-solid fa-wrench', 'bg' => '#f1f5f9', 'color' => '#64748b'];
            ?>
            <div class="item-row">
                <div class="item-name">
                    <i class="<?= $style['icon'] ?> item-icon" style="color: <?= $style['color'] ?>;"></i>
                    <?= htmlspecialchars($item['item_name']) ?>
                </div>
                <div class="item-qty">
                    x<?= $item['quantity'] ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<!-- Image Modal -->
<div id="imageModal" class="modal">
    <span class="close-btn" onclick="closeModal()">&times;</span>
    <img id="modalImage" src="">
</div>

<script>
    function openModal(src) {
        document.getElementById('imageModal').classList.add('show');
        document.getElementById('modalImage').src = src;
    }
    function closeModal() {
        document.getElementById('imageModal').classList.remove('show');
    }
    document.getElementById('imageModal').addEventListener('click', function(e) {
        if (e.target === this) closeModal();
    });
</script>

</body>
</html>
