<?php
require_once 'connect.php';

$message_result = "";

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $line_bot_token = "FV0cyGG8zsDI62HFrGCXx96TYZjVC0TrzvYSWkyEa+0C4/xFSk6yDVAcKIqp+Ptjc2MqzD/7Ix9O4xtbBPhQvuKBVdAtVsyxVWaQkxnSrzdSoqrSy0lt9ScXm6BpMlnwqbAGeA5ti1Ev2/D2aSMlagdB04t89/1O/w1cDnyilFU=";
    $test_image_url = trim($_POST['test_image_url'] ?? '');

    try {
        // 1. ดึง line_uid ของ monitor ทั้งหมด
        $stmtAllMonitors = $pdo->query("SELECT line_uid FROM students WHERE role = 'monitor' AND line_uid IS NOT NULL AND line_uid != ''");
        $monitor_uids = $stmtAllMonitors->fetchAll(PDO::FETCH_COLUMN);

        if (empty($monitor_uids)) {
            $message_result = "<div class='alert alert-danger'>❌ ไม่พบนักศึกษาที่มีสถานะเป็น monitor และมี line_uid ในระบบ<br>กรุณาเพิ่ม line_uid ให้กับนักศึกษาและตั้งค่า role = 'monitor' ในฐานข้อมูลก่อนครับ</div>";
        } else {
            // สร้างข้อความ
            $messages_array = [
                [
                    'type' => 'text',
                    'text' => '🔔 ทดสอบระบบ: นี่คือข้อความทดสอบจากหน้าเว็บ' . ($test_image_url ? "\nลิงก์รูปที่ทดสอบ: $test_image_url" : "")
                ]
            ];

            // ถ้าระบุ URL รูปมาด้วย ให้แนบ image object ไปด้วย
            if (!empty($test_image_url)) {
                $messages_array[] = [
                    'type' => 'image',
                    'originalContentUrl' => $test_image_url,
                    'previewImageUrl' => $test_image_url
                ];
            }

            // สร้างข้อมูลส่ง
            $post_data = [
                'to' => $monitor_uids,
                'messages' => $messages_array
            ];

            // ยิง cURL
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
            $error = curl_error($ch);
            curl_close($ch);

            $message_result = "<div class='alert alert-info'>";
            $message_result .= "<strong>จำนวน UID ที่ส่ง:</strong> " . count($monitor_uids) . " คน<br>";
            $message_result .= "<strong>HTTP Status Code:</strong> " . $httpcode . "<br>";
            if ($error) {
                $message_result .= "<strong>cURL Error:</strong> " . htmlspecialchars($error) . "<br>";
            }
            $message_result .= "<strong>LINE API Response:</strong> <pre class='mt-2 p-2 bg-light'>" . htmlspecialchars($result) . "</pre>";
            $message_result .= "</div>";

            if ($httpcode == 200) {
                $message_result .= "<div class='alert alert-success'>✅ ส่งสำเร็จ! (สถานะ 200) เช็คในแอป LINE ดูครับว่ารูปขึ้นไหม</div>";
            } else {
                $message_result .= "<div class='alert alert-warning'>⚠️ มีบางอย่างผิดพลาด (สถานะ $httpcode) ลองตรวจสอบข้อความใน Response ดูครับ (ถ้าขึ้น 400 แสดงว่า URL รูปอาจจะผิดกฎของ LINE)</div>";
            }
        }
    } catch (Exception $e) {
        $message_result = "<div class='alert alert-danger'>Exception Error: " . $e->getMessage() . "</div>";
    }
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ทดสอบ LINE API</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body { background-color: #f8fafc; padding-top: 50px; font-family: sans-serif; }
        .card { border: none; border-radius: 12px; box-shadow: 0 4px 12px rgba(0,0,0,0.1); }
    </style>
</head>
<body>
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-md-8">
                <div class="card p-4">
                    <h3 class="text-center mb-4">หน้าทดสอบส่งรูปผ่าน LINE</h3>
                    
                    <form method="POST" class="text-center">
                        <div class="mb-4 text-start">
                            <label class="form-label fw-bold">URL รูปภาพที่ต้องการทดสอบส่ง (ต้องเป็น HTTPS)</label>
                            <input type="url" name="test_image_url" class="form-control form-control-lg" placeholder="เช่น https://itbru.com/dorm_repair/uploads/xxxx.jpg">
                            <div class="form-text text-danger">ถ้าเว้นว่างไว้ จะเป็นการทดสอบส่งแค่ข้อความธรรมดา</div>
                        </div>
                        <button type="submit" class="btn btn-success btn-lg px-5 py-3 fw-bold rounded-pill shadow-sm">
                            <i class="bi bi-send"></i> กดเพื่อส่งทดสอบ
                        </button>
                    </form>

                    <hr class="my-4">

                    <h5 class="mb-3">ผลลัพธ์การส่ง:</h5>
                    <?php if (!empty($message_result)) { echo $message_result; } else { echo "<p class='text-muted'>รอการทดสอบ...</p>"; } ?>
                    
                </div>
            </div>
        </div>
    </div>
</body>
</html>
