<?php
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");

if ($_SERVER["REQUEST_METHOD"] === "OPTIONS") {
    http_response_code(204);
    exit;
}

require_once "../../config/db.php";

function respond(int $code, array $payload): void
{
    http_response_code($code);
    echo json_encode($payload);
    exit;
}

$executiveId = max(0, (int)($_GET["executive_id"] ?? 0));
$search = trim($_GET["search"] ?? "");
$from = trim($_GET["from"] ?? "");
$to = trim($_GET["to"] ?? "");

foreach (["from" => $from, "to" => $to] as $field => $date) {
    if ($date !== "" && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        respond(400, ["status" => "error", "message" => "Invalid {$field} date.", "data" => []]);
    }
}

$adminPointsSql = "COALESCE((
    SELECT SUM(pt.points)
    FROM points pt
    JOIN purchases p ON (
        pt.purchase_id = p.id OR
        (p.transaction_id IS NOT NULL AND pt.reference_id = p.transaction_id)
    )
    WHERE pt.role = 'admin'
      AND UPPER(p.status) IN ('CONFIRMED', 'APPROVED')
      AND (
        p.shop_id IN (SELECT s.id FROM shops s WHERE s.executive_id = e.id)
        OR p.shop_id IN (SELECT s.user_id FROM shops s WHERE s.executive_id = e.id)
        OR p.service_id IN (SELECT s.id FROM services s WHERE s.executive_id = e.id)
        OR p.service_id IN (SELECT s.service_id FROM services s WHERE s.executive_id = e.id)
        OR p.seller_id IN (SELECT s.id FROM sellers s WHERE s.executive_id = e.id)
        OR p.seller_id IN (SELECT s.seller_id FROM sellers s WHERE s.executive_id = e.id)
      )
), 0)";

try {
    if ($executiveId > 0) {
        $profileStmt = $pdo->prepare("
            SELECT e.id, e.user_id, u.name, u.phone, u.email,
                   (SELECT COUNT(*) FROM shops s WHERE s.executive_id = e.id) AS shops_count,
                   (SELECT COUNT(*) FROM services s WHERE s.executive_id = e.id) AS services_count,
                   (SELECT COUNT(*) FROM sellers s WHERE s.executive_id = e.id) AS sellers_count,
                   {$adminPointsSql} AS admin_profit
            FROM executives e
            LEFT JOIN users u ON u.id = e.user_id
            WHERE e.id = :executive_id
            LIMIT 1
        ");
        $profileStmt->execute(["executive_id" => $executiveId]);
        $executive = $profileStmt->fetch(PDO::FETCH_ASSOC);

        if (!$executive) {
            respond(404, ["status" => "error", "message" => "Executive not found.", "data" => null]);
        }

        $merchantStmt = $pdo->prepare("
            SELECT merchant_type, merchant_name, phone, email, wallet, status, created_at
            FROM (
                SELECT 'shop' AS merchant_type, COALESCE(s.name, 'Unnamed shop') AS merchant_name,
                       COALESCE(u.phone, '') AS phone, COALESCE(s.email, u.email, '') AS email,
                       COALESCE(s.wallet_balance, 0) AS wallet, s.status, s.created_at
                FROM shops s
                LEFT JOIN users u ON u.id = s.user_id
                WHERE s.executive_id = :shop_executive_id
                UNION ALL
                SELECT 'service', COALESCE(s.name, 'Unnamed service'), COALESCE(s.phone, u.phone, ''),
                       COALESCE(s.email, u.email, ''), COALESCE(s.wallet_balance, 0), s.status, s.created_at
                FROM services s
                LEFT JOIN users u ON u.id = s.service_id
                WHERE s.executive_id = :service_executive_id
                UNION ALL
                SELECT 'seller', COALESCE(s.name, 'Unnamed seller'), COALESCE(s.phone, u.phone, ''),
                       COALESCE(s.email, u.email, ''), COALESCE(s.wallet_balance, s.wallet, 0), s.status, s.created_at
                FROM sellers s
                LEFT JOIN users u ON u.id = s.seller_id
                WHERE s.executive_id = :seller_executive_id
            ) merchants
            WHERE (:search_name = '' OR merchant_name LIKE :name_like OR phone LIKE :phone_like OR email LIKE :email_like)
              AND (:from_empty = '' OR DATE(created_at) >= :from_date)
              AND (:to_empty = '' OR DATE(created_at) <= :to_date)
            ORDER BY merchant_type ASC, merchant_name ASC
        ");
        $like = "%{$search}%";
        $merchantStmt->execute([
            "shop_executive_id" => $executiveId,
            "service_executive_id" => $executiveId,
            "seller_executive_id" => $executiveId,
            "search_name" => $search,
            "name_like" => $like,
            "phone_like" => $like,
            "email_like" => $like,
            "from_empty" => $from,
            "from_date" => $from,
            "to_empty" => $to,
            "to_date" => $to,
        ]);
        $merchants = $merchantStmt->fetchAll(PDO::FETCH_ASSOC);
        respond(200, ["status" => "success", "data" => [
            "executive" => $executive,
            "merchants" => $merchants,
        ]]);
    }

    $stmt = $pdo->prepare("
        SELECT e.id, e.user_id, u.name, u.phone, u.email,
               (SELECT COUNT(*) FROM shops s WHERE s.executive_id = e.id) AS shops_count,
               (SELECT COUNT(*) FROM services s WHERE s.executive_id = e.id) AS services_count,
               (SELECT COUNT(*) FROM sellers s WHERE s.executive_id = e.id) AS sellers_count,
               {$adminPointsSql} AS admin_profit
        FROM executives e
        LEFT JOIN users u ON u.id = e.user_id
        WHERE (:search = '' OR u.name LIKE :name_like OR u.phone LIKE :phone_like OR u.email LIKE :email_like)
        ORDER BY u.name ASC, e.id ASC
    ");
    $like = "%{$search}%";
    $stmt->execute([
        "search" => $search,
        "name_like" => $like,
        "phone_like" => $like,
        "email_like" => $like,
    ]);

    respond(200, ["status" => "success", "data" => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
} catch (Throwable $e) {
    error_log("Executive report API error: " . $e->getMessage());
    respond(500, ["status" => "error", "message" => "Unable to load executive report data.", "data" => []]);
}
