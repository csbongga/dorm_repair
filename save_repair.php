<?php
/**
 * บันทึกข้อมูลใบแจ้งซ่อมหอพัก (save_repair.php)
 * พัฒนาโดย Senior Frontend & PHP Developer สำหรับระบบแจ้งซ่อมหอพัก (dorm_repair)
 */

header('Content-Type: text/html; charset=utf-8');
require_once 'connect.php';
require_once 'includes/image_resize.php';

$success = false;
$error_message = '';
$ticket_id = '';

// ตรวจสอบชนิดการรับส่งข้อมูล (ต้องเป็น POST เท่านั้น)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // รับข้อมูลและทำความสะอาดข้อมูลเบื้องต้น
    $student_id       = trim($_POST['student_id'] ?? '');
    $reporter_name    = trim($_POST['fullname'] ?? '');
    $room_id          = filter_var($_POST['room_id'] ?? null, FILTER_VALIDATE_INT);
    $additional_desc  = trim($_POST['description'] ?? '');
    $selected_items   = $_POST['repair_items'] ?? [];
    $repair_quantities = $_POST['repair_quantities'] ?? []; // array [item_master_id => quantity]

    // 1. ตรวจสอบข้อมูลจำเป็นเบื้องต้น
    if (empty($student_id) || empty($reporter_name) || !$room_id || empty($selected_items)) {
        $error_message = 'ข้อมูลไม่ครบถ้วน กรุณากรอกรหัสนักศึกษา ชื่อ เลือกห้องพัก และเลือกอุปกรณ์แจ้งซ่อมอย่างน้อย 1 รายการ';
    } else {
        try {
            // === ป้องกันการแจ้งซ่อมซ้ำ (Double Submit หรือ ห้องเดียวกันแจ้งพร้อมกัน) ===
            // ตรวจสอบว่าใน 5 นาทีที่ผ่านมา ห้องนี้มีการแจ้งซ่อมหรือไม่
            $stmtDup = $pdo->prepare("SELECT COUNT(*) FROM repair_requests WHERE room_id = :room_id AND created_at >= DATE_SUB(NOW(), INTERVAL 5 MINUTE)");
            $stmtDup->execute(['room_id' => $room_id]);
            if ($stmtDup->fetchColumn() > 0) {
                $error_message = 'ห้องพักนี้เพิ่งมีการแจ้งซ่อมเข้ามาในระบบเมื่อไม่กี่นาทีที่ผ่านมา กรุณารอสักครู่หรือตรวจสอบประวัติการแจ้งซ่อมเพื่อป้องกันการแจ้งซ้ำครับ';
            } else {
                // ดึงข้อมูลเบอร์โทรศัพท์ของนักศึกษาโดยอัตโนมัติจากฐานข้อมูล
                $phoneStmt = $pdo->prepare("SELECT phone FROM students WHERE student_id = :student_id LIMIT 1");
                $phoneStmt->execute(['student_id' => $student_id]);
                $studentPhone = $phoneStmt->fetchColumn();
                $reporter_phone = $studentPhone ? $studentPhone : null;

            // 2. จัดการเรื่องอัปโหลดรูปภาพหลายรูป (Multiple Images Upload)
            $uploaded_files = [];
            if (isset($_FILES['repair_images']) && is_array($_FILES['repair_images']['name'])) {
                $files = $_FILES['repair_images'];
                $fileCount = count($files['name']);
                
                // ตรวจสอบเบื้องต้น
                if ($fileCount === 0 || empty($files['name'][0])) {
                    $error_message = 'กรุณาอัปโหลดรูปภาพประกอบอย่างน้อย 1 รูป';
                } else {
                    for ($i = 0; $i < $fileCount; $i++) {
                        if ($files['error'][$i] === UPLOAD_ERR_OK) {
                            $fileTmpPath   = $files['tmp_name'][$i];
                            $fileName      = $files['name'][$i];
                            $fileSize      = $files['size'][$i];
                            
                            // ตรวจสอบนามสกุลไฟล์
                            $fileNameCmps  = explode(".", $fileName);
                            $fileExtension = strtolower(end($fileNameCmps));
                            $allowedExtensions = ['jpg', 'jpeg', 'png'];

                            if (in_array($fileExtension, $allowedExtensions)) {
                                // จำกัดขนาดไฟล์ที่ 5MB ต่อรูป
                                if ($fileSize <= 5 * 1024 * 1024) {
                                    // สร้างโฟลเดอร์สำหรับเก็บรูปภาพหากยังไม่มี
                                    $uploadDir = 'uploads/';
                                    if (!is_dir($uploadDir)) {
                                        mkdir($uploadDir, 0755, true);
                                    }

                                    // ตั้งชื่อไฟล์ใหม่เพื่อป้องกันชื่อซ้ำและตัดอักขระพิเศษออก
                                    $newFileName = 'repair_' . date('Ymd_His') . '_' . uniqid() . '_' . $i . '.' . $fileExtension;
                                    $dest_path = $uploadDir . $newFileName;

                                    if (resizeAndSave($fileTmpPath, $dest_path)) {
                                        $uploaded_files[] = $dest_path;
                                    } else {
                                        $error_message = "ไม่สามารถอัปโหลดไฟล์รูปภาพลำดับที่ " . ($i + 1) . " ได้";
                                        break;
                                    }
                                } else {
                                    $error_message = "รูปภาพลำดับที่ " . ($i + 1) . " มีขนาดใหญ่เกินกว่า 5MB ที่กำหนดไว้";
                                    break;
                                }
                            } else {
                                $error_message = "รูปภาพลำดับที่ " . ($i + 1) . " มีรูปแบบไม่ถูกต้อง รองรับเฉพาะ .jpg, .jpeg และ .png";
                                break;
                            }
                        } else {
                            $error_message = "เกิดข้อผิดพลาดในการอัปโหลดรูปภาพลำดับที่ " . ($i + 1);
                            break;
                        }
                    }
                }
            } else {
                $error_message = 'กรุณาอัปโหลดรูปภาพประกอบอุปกรณ์ที่ชำรุดอย่างน้อย 1 รูป';
            }

            // หากจัดการเรื่องรูปภาพเสร็จสิ้นและไม่มีข้อผิดพลาด
            if (empty($error_message)) {
                // 3. เริ่มต้น Database Transaction เพื่อความถูกต้อง 100%
                $pdo->beginTransaction();

                // สร้าง Ticket ID แบบสุ่มและเป็นเอกลักษณ์ (Unique)
                // รูปแบบ: REP-ปีเดือนวัน-สุ่มสี่ตัว (เช่น REP-20260527-4859)
                do {
                    $random_suffix = str_pad(rand(1, 9999), 4, '0', STR_PAD_LEFT);
                    $temp_ticket = 'REP-' . date('Ymd') . '-' . $random_suffix;

                    // เช็คว่ามีซ้ำในระบบหรือไม่
                    $stmtCheck = $pdo->prepare("SELECT COUNT(*) FROM repair_requests WHERE ticket_id = ?");
                    $stmtCheck->execute([$temp_ticket]);
                    $exists = $stmtCheck->fetchColumn() > 0;
                } while ($exists);

                $ticket_id = $temp_ticket;

                // 4. บันทึกลงตารางแจ้งซ่อมหลัก (repair_requests)
                $insertRequest = $pdo->prepare("
                    INSERT INTO repair_requests (ticket_id, room_id, student_id, reporter_type, reporter_name, reporter_phone, additional_details, status) 
                    VALUES (:ticket_id, :room_id, :student_id, 'student', :reporter_name, :reporter_phone, :additional_details, 'รอดำเนินการ')
                ");
                $insertRequest->execute([
                    'ticket_id'          => $ticket_id,
                    'room_id'            => $room_id,
                    'student_id'         => $student_id,
                    'reporter_name'      => $reporter_name,
                    'reporter_phone'     => $reporter_phone,
                    'additional_details' => $additional_desc
                ]);

                // ดึงรหัสแจ้งซ่อมล่าสุดเพื่อนำมาเป็น Foreign Key
                $request_id = $pdo->lastInsertId();

                // 5. บันทึกรูปภาพประกอบหลายรูปลงตาราง (repair_images)
                if (!empty($uploaded_files)) {
                    $insertImage = $pdo->prepare("
                        INSERT INTO repair_images (request_id, image_url) 
                        VALUES (:request_id, :image_url)
                    ");
                    foreach ($uploaded_files as $image_path) {
                        $insertImage->execute([
                            'request_id' => $request_id,
                            'image_url'  => $image_path
                        ]);
                    }
                }

                // 6. บันทึกรายการชิ้นส่วนอุปกรณ์ที่ชำรุดรายชิ้นลงในตาราง (repair_items)
                $insertItem = $pdo->prepare("
                    INSERT INTO repair_items (request_id, item_master_id, quantity, status)
                    VALUES (:request_id, :item_master_id, :quantity, 'รอดำเนินการ')
                ");
                foreach ($selected_items as $item_master_id) {
                    $item_id = filter_var($item_master_id, FILTER_VALIDATE_INT);
                    // ใช้ค่าจำนวนที่ผู้ใช้ระบุ ถ้าไม่มีหรือ <= 0 ใช้ 1
                    $qty = isset($repair_quantities[$item_id]) ? max(1, (int)$repair_quantities[$item_id]) : 1;
                    $insertItem->execute([
                        'request_id'     => $request_id,
                        'item_master_id' => $item_id,
                        'quantity'       => $qty
                    ]);
                }

                // ยืนยันการทำรายการทั้งหมดสำเร็จ
                $pdo->commit();
                $success = true;

                // ---------------------------------------------------------
                // 7. แจ้งเตือนผ่าน LINE Messaging API ไปยัง Monitor (ผู้ดูแล)
                // ---------------------------------------------------------
                // ตั้งค่า LINE Channel Access Token ของ LINE Official Account (Bot)
                $line_bot_token = "FV0cyGG8zsDI62HFrGCXx96TYZjVC0TrzvYSWkyEa+0C4/xFSk6yDVAcKIqp+Ptjc2MqzD/7Ix9O4xtbBPhQvuKBVdAtVsyxVWaQkxnSrzdSoqrSy0lt9ScXm6BpMlnwqbAGeA5ti1Ev2/D2aSMlagdB04t89/1O/w1cDnyilFU="; 
                
                if (!empty($line_bot_token)) {
                    try {
                        // 1. ดึง line_uid ของนักศึกษาที่เป็น monitor ทั้งหมดในระบบ
                        $stmtAllMonitors = $pdo->query("SELECT line_uid FROM students WHERE role = 'monitor' AND line_uid IS NOT NULL AND line_uid != ''");
                        $monitor_uids = $stmtAllMonitors->fetchAll(PDO::FETCH_COLUMN);

                        // หากพบ Monitor ที่มี line_uid
                        if (!empty($monitor_uids)) {
                            // ดึงข้อมูลหอพักและห้อง
                            $stmtRoom = $pdo->prepare("SELECT r.room_number, d.name AS dorm_name FROM rooms r JOIN dorms d ON r.dorm_id = d.id WHERE r.id = ?");
                            $stmtRoom->execute([$room_id]);
                            $roomInfo = $stmtRoom->fetch(PDO::FETCH_ASSOC);
                            $room_text = $roomInfo ? ($roomInfo['dorm_name'] . " ห้อง " . $roomInfo['room_number']) : "ไม่ทราบห้องพัก";

                            // ดึงชื่อรายการอุปกรณ์ที่แจ้งซ่อม
                            $stmtItems = $pdo->prepare("SELECT item_name FROM repair_items_master WHERE id = ?");
                            $item_names = [];
                            foreach ($selected_items as $item_master_id) {
                                $stmtItems->execute([$item_master_id]);
                                if ($name = $stmtItems->fetchColumn()) {
                                    $item_names[] = $name;
                                }
                            }
                            $items_text = implode(', ', $item_names);

                            // ---------------------------------------------------------
                            // เตรียมเนื้อหาแบบ Flex Message
                            // ---------------------------------------------------------
                            $flex_body_contents = [
                                [
                                    "type" => "box",
                                    "layout" => "baseline",
                                    "spacing" => "sm",
                                    "contents" => [
                                        ["type" => "text", "text" => "ใบงาน", "color" => "#aaaaaa", "size" => "sm", "flex" => 2],
                                        ["type" => "text", "text" => $ticket_id, "wrap" => true, "color" => "#333333", "size" => "sm", "flex" => 5, "weight" => "bold"]
                                    ]
                                ],
                                [
                                    "type" => "box",
                                    "layout" => "baseline",
                                    "spacing" => "sm",
                                    "contents" => [
                                        ["type" => "text", "text" => "ผู้แจ้ง", "color" => "#aaaaaa", "size" => "sm", "flex" => 2],
                                        ["type" => "text", "text" => $reporter_name, "wrap" => true, "color" => "#333333", "size" => "sm", "flex" => 5]
                                    ]
                                ],
                                [
                                    "type" => "box",
                                    "layout" => "baseline",
                                    "spacing" => "sm",
                                    "contents" => [
                                        ["type" => "text", "text" => "เบอร์โทร", "color" => "#aaaaaa", "size" => "sm", "flex" => 2],
                                        ["type" => "text", "text" => ($reporter_phone ?: "-"), "wrap" => true, "color" => "#333333", "size" => "sm", "flex" => 5]
                                    ]
                                ],
                                [
                                    "type" => "box",
                                    "layout" => "baseline",
                                    "spacing" => "sm",
                                    "contents" => [
                                        ["type" => "text", "text" => "สถานที่", "color" => "#aaaaaa", "size" => "sm", "flex" => 2],
                                        ["type" => "text", "text" => $room_text, "wrap" => true, "color" => "#333333", "size" => "sm", "flex" => 5]
                                    ]
                                ],
                                [
                                    "type" => "box",
                                    "layout" => "baseline",
                                    "spacing" => "sm",
                                    "contents" => [
                                        ["type" => "text", "text" => "รายการ", "color" => "#aaaaaa", "size" => "sm", "flex" => 2],
                                        ["type" => "text", "text" => $items_text, "wrap" => true, "color" => "#e53935", "size" => "sm", "flex" => 5, "weight" => "bold"]
                                    ]
                                ],
                                [
                                    "type" => "box",
                                    "layout" => "baseline",
                                    "spacing" => "sm",
                                    "contents" => [
                                        ["type" => "text", "text" => "รายละเอียด", "color" => "#aaaaaa", "size" => "sm", "flex" => 2],
                                        ["type" => "text", "text" => ($additional_desc ?: "-"), "wrap" => true, "color" => "#333333", "size" => "sm", "flex" => 5]
                                    ]
                                ]
                            ];

                            $flex_bubble = [
                                "type" => "bubble",
                                "header" => [
                                    "type" => "box",
                                    "layout" => "vertical",
                                    "contents" => [
                                        [
                                            "type" => "text",
                                            "text" => "🔔 แจ้งซ่อมหอพักใหม่",
                                            "weight" => "bold",
                                            "size" => "lg",
                                            "color" => "#ffffff"
                                        ]
                                    ],
                                    "backgroundColor" => "#06C755" // สีเขียว LINE
                                ],
                                "body" => [
                                    "type" => "box",
                                    "layout" => "vertical",
                                    "contents" => $flex_body_contents
                                ],
                                "footer" => [
                                    "type" => "box",
                                    "layout" => "vertical",
                                    "spacing" => "sm",
                                    "contents" => [
                                        [
                                            "type" => "button",
                                            "style" => "link",
                                            "height" => "sm",
                                            "action" => [
                                                "type" => "uri",
                                                "label" => "ดูรายละเอียดเพิ่มเติม",
                                                "uri" => "https://itbru.com/dorm_repair/repair_detail.php?ticket_id=" . urlencode($ticket_id)
                                            ]
                                        ],
                                        [
                                            "type" => "button",
                                            "style" => "primary",
                                            "height" => "sm",
                                            "action" => [
                                                "type" => "uri",
                                                "label" => "งานทั้งหมด",
                                                "uri" => "https://itbru.com/dorm_repair/technician_report.php"
                                            ]
                                        ]
                                    ],
                                    "flex" => 0
                                ]
                            ];

                            // สร้าง Array ข้อความหลัก
                            $messages_array = [];
                            
                            // จัดการเรื่องรูปภาพ (ใช้รูปแรกเป็น Hero อย่างเดียว ไม่ต้องวนลูปส่งหลายรูปแล้ว)
                            if (!empty($uploaded_files)) {
                                $first_image_url = "https://itbru.com/dorm_repair/" . $uploaded_files[0];
                                
                                // รูปแรก ยัดเข้าเป็น Hero (หน้าปก) ของ Flex Message
                                $flex_bubble["hero"] = [
                                    "type" => "image",
                                    "url" => $first_image_url,
                                    "size" => "full",
                                    "aspectRatio" => "20:13",
                                    "aspectMode" => "cover",
                                    "action" => [
                                        "type" => "uri",
                                        "uri" => $first_image_url
                                    ]
                                ];
                            }
                            
                            // ส่งแค่ Flex Message อย่างเดียว (1 บอลลูน)
                            $messages_array[] = [
                                "type" => "flex",
                                "altText" => "🔔 แจ้งซ่อมใหม่: " . $room_text,
                                "contents" => $flex_bubble
                            ];

                            // ข้อมูลที่จะส่งให้ LINE Messaging API (Multicast) เพื่อส่งหลายคนพร้อมกัน
                            $post_data = [
                                'to' => $monitor_uids,
                                'messages' => $messages_array
                            ];

                            // ส่งข้อมูลผ่าน cURL ไปที่ LINE Messaging API
                            $ch = curl_init('https://api.line.me/v2/bot/message/multicast');
                            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, "POST");
                            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($post_data));
                            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                                'Content-Type: application/json',
                                'Authorization: Bearer ' . $line_bot_token
                            ]);
                            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
                            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, 0);
                            $result = curl_exec($ch);
                            $httpcode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                            curl_close($ch);

                            // บันทึก Log ผลลัพธ์เพื่อใช้ตรวจสอบปัญหา
                            $log_message = date('Y-m-d H:i:s') . " - HTTP: $httpcode - Response: $result - UIDs: " . implode(',', $monitor_uids) . "\n";
                            file_put_contents('line_log.txt', $log_message, FILE_APPEND);
                        } else {
                            // ถ้าไม่พบ Monitor ในฐานข้อมูล ให้บันทึก Log ไว้ดู
                            file_put_contents('line_log.txt', date('Y-m-d H:i:s') . " - ไม่พบนักศึกษาที่มี role='monitor' และมี line_uid ในระบบ\n", FILE_APPEND);
                        }
                    } catch (Exception $e) {
                        // ไม่ต้องหยุดทำงานหลักหากส่ง LINE ไม่สำเร็จ
                        file_put_contents('line_log.txt', date('Y-m-d H:i:s') . " - Exception: " . $e->getMessage() . "\n", FILE_APPEND);
                        error_log("LINE Messaging API Error: " . $e->getMessage());
                    }
                }
            }
            } // Close the duplicate check else block
        } catch (PDOException $e) {
            // ม้วนกลับข้อมูลทั้งหมดกรณีเกิดข้อผิดพลาด
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log("Save Repair Database Failure: " . $e->getMessage());
            $error_message = 'เกิดข้อผิดพลาดทางระบบฐานข้อมูล: ' . $e->getMessage();
        }
    }
} else {
    $error_message = 'ไม่สนับสนุนการเข้าใช้งานด้วยรูปแบบส่งข้อมูลดังกล่าว';
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>สถานะการส่งข้อมูลแจ้งซ่อม</title>
    <!-- Google Font (Kanit) -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Kanit:wght@300;400;500;600&display=swap" rel="stylesheet">
    <!-- SweetAlert2 -->
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        body {
            font-family: 'Kanit', sans-serif;
            background-color: #f8fafc;
            display: flex;
            justify-content: center;
            align-items: center;
            height: 100vh;
            margin: 0;
        }
    </style>
</head>
<body>

    <?php if ($success): ?>
        <script>
            Swal.fire({
                title: 'ส่งแจ้งซ่อมสำเร็จ! 🛠️',
                html: 'ระบบได้รับเรื่องแจ้งซ่อมของท่านเรียบร้อยแล้ว<br>หมายเลขใบงาน: <strong style="color: #06C755; font-size: 1.25rem;"><?= htmlspecialchars($ticket_id) ?></strong>',
                icon: 'success',
                confirmButtonText: 'ตกลง',
                confirmButtonColor: '#06C755',
                allowOutsideClick: false
            }).then((result) => {
                if (result.isConfirmed) {
                    // ส่งผู้ใช้งานไปยังหน้าติดตามสถานะงานแจ้งซ่อมทันทีเมื่อทำรายการสำเร็จ
                    window.location.href = 'repair_status.php';
                }
            });
        </script>
    <?php else: ?>
        <script>
            Swal.fire({
                title: 'ไม่สามารถบันทึกได้! ❌',
                text: '<?= htmlspecialchars($error_message, ENT_QUOTES, 'UTF-8') ?>',
                icon: 'error',
                confirmButtonText: 'กลับไปแก้ไขข้อมูล',
                confirmButtonColor: '#dc3545',
                allowOutsideClick: false
            }).then((result) => {
                if (result.isConfirmed) {
                    // ย้อนกลับไปหน้าฟอร์มเพื่อไม่ให้ข้อมูลที่กรอกไว้แล้วหายไป
                    window.history.back();
                }
            });
        </script>
    <?php endif; ?>

</body>
</html>
