<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../helpers/jwt.php';
$uid = require_auth();

$stmt = $pdo->prepare("
    SELECT id, scan_date, gender, height_cm, weight_kg,
           neck_cm, waist_cm, hip_cm, body_fat_percent,
           photo_front_path, photo_side_path
    FROM body_scans
    WHERE user_id = ?
    ORDER BY scan_date DESC
    LIMIT 1
");
$stmt->execute([$uid]);
$row = $stmt->fetch(PDO::FETCH_ASSOC);

echo json_encode($row ?: new stdClass());
