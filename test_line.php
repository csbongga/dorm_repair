<?php
require_once 'connect.php';

// 1. ตรวจสอบว่ามี monitor ในระบบหรือไม่
$stmtAllMonitors = $pdo->query("SELECT student_id, name, line_uid FROM students WHERE role = 'monitor'");
$monitors = $stmtAllMonitors->fetchAll(PDO::FETCH_ASSOC);

echo "Monitors in DB: \n";
print_r($monitors);

// 2. ดึง line_uid ที่ใช้ส่งได้
$valid_uids = [];
foreach ($monitors as $m) {
    if (!empty($m['line_uid'])) {
        $valid_uids[] = $m['line_uid'];
    }
}
echo "\nValid line_uids: \n";
print_r($valid_uids);

// 3. ทดสอบส่งข้อความ (ถ้ามี line_uid)
if (!empty($valid_uids)) {
    // อ่าน Token จาก save_repair.php
    $content = file_get_contents('save_repair.php');
    preg_match('/\$line_bot_token\s*=\s*"([^"]+)";/', $content, $matches);
    $token = $matches[1] ?? '';
    
    if ($token) {
        $post_data = [
            'to' => $valid_uids,
            'messages' => [
                [
                    'type' => 'text',
                    'text' => '🔔 ทดสอบระบบแจ้งเตือนจากระบบหอพัก'
                ]
            ]
        ];

        $ch = curl_init('https://api.line.me/v2/bot/message/multicast');
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, "POST");
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($post_data));
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $token
        ]);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, 0);
        $result = curl_exec($ch);
        $httpcode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        
        echo "\nLINE API Response HTTP Code: " . $httpcode . "\n";
        echo "LINE API Response Body: " . $result . "\n";
    } else {
        echo "Could not find token in save_repair.php\n";
    }
}
?>
