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

$report = strtolower(trim($_GET["report"] ?? "sales"));
$search = trim($_GET["search"] ?? "");
$from = trim($_GET["from"] ?? "");
$to = trim($_GET["to"] ?? "");
$merchantType = strtolower(trim($_GET["merchant_type"] ?? ""));
$merchantId = (int)($_GET["merchant_id"] ?? 0);

if (!in_array($report, ["sales", "transactions", "merchant-transactions"], true)) {
    respond(400, ["status" => "error", "message" => "Invalid report type.", "data" => []]);
}

if ($report === "merchant-transactions" && (!in_array($merchantType, ["shop", "service", "seller"], true) || $merchantId < 1)) {
    respond(400, ["status" => "error", "message" => "A valid merchant type and ID are required.", "data" => []]);
}

foreach (["from" => $from, "to" => $to] as $field => $date) {
    if ($date !== "" && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        respond(400, ["status" => "error", "message" => "Invalid {$field} date.", "data" => []]);
    }
}

try {
    $merchantSql = "
        SELECT merchant_type, merchant_id, account_id, merchant_name, wallet, fixed_percentage
        FROM (
            SELECT 'shop' AS merchant_type, s.id AS merchant_id, s.user_id AS account_id, COALESCE(s.name, 'Unnamed shop') AS merchant_name,
                   COALESCE(s.wallet_balance, 0) AS wallet,
                   COALESCE((SELECT MAX(mc.commission) FROM merchant_categories mc WHERE mc.merchant_type = 'shop' AND mc.merchant_id = s.id AND mc.status = 'active'), 0) AS fixed_percentage
            FROM shops s
            UNION ALL
            SELECT 'service', s.id, s.service_id, COALESCE(s.name, 'Unnamed service'), COALESCE(s.wallet_balance, 0),
                   COALESCE((SELECT MAX(mc.commission) FROM merchant_categories mc WHERE mc.merchant_type = 'service' AND mc.merchant_id = s.id AND mc.status = 'active'), 0)
            FROM services s
            UNION ALL
            SELECT 'seller', s.id, s.seller_id, COALESCE(s.name, 'Unnamed seller'), COALESCE(s.wallet_balance, s.wallet, 0),
                   COALESCE((SELECT MAX(mc.commission) FROM merchant_categories mc WHERE mc.merchant_type = 'seller' AND mc.merchant_id = s.id AND mc.status = 'active'), 0)
            FROM sellers s
        ) merchants
    ";

    if ($report === "sales") {
        $sql = "
            SELECT m.merchant_id, m.merchant_name AS merchant, m.merchant_type AS type, m.wallet,
                   m.fixed_percentage AS discount,
                   COALESCE((
                       SELECT SUM(pt.points)
                       FROM purchases admin_purchase
                       JOIN points pt ON (
                           pt.purchase_id = admin_purchase.id OR
                           (admin_purchase.transaction_id IS NOT NULL AND pt.reference_id = admin_purchase.transaction_id)
                       )
                       WHERE pt.role = 'admin'
                         AND UPPER(admin_purchase.status) IN ('CONFIRMED', 'APPROVED')
                         AND (
                           (m.merchant_type = 'shop' AND (admin_purchase.shop_id = m.merchant_id OR admin_purchase.shop_id = m.account_id)) OR
                           (m.merchant_type = 'service' AND (admin_purchase.service_id = m.merchant_id OR admin_purchase.service_id = m.account_id)) OR
                           (m.merchant_type = 'seller' AND (admin_purchase.seller_id = m.merchant_id OR admin_purchase.seller_id = m.account_id))
                         )
                   ), 0) AS admin_profit,
                   COALESCE(SUM(CASE WHEN UPPER(p.status) IN ('CONFIRMED', 'APPROVED') THEN p.amount ELSE 0 END), 0) AS approved,
                   COALESCE(SUM(CASE WHEN UPPER(p.status) IN ('REJECTED', 'DECLINED') THEN p.amount ELSE 0 END), 0) AS declined,
                   COALESCE(SUM(CASE WHEN UPPER(p.status) = 'PENDING' THEN p.amount ELSE 0 END), 0) AS pending
            FROM ({$merchantSql}) m
            LEFT JOIN purchases p ON (
                (m.merchant_type = 'shop' AND p.shop_id = m.merchant_id) OR
                (m.merchant_type = 'service' AND p.service_id = m.merchant_id) OR
                (m.merchant_type = 'seller' AND p.seller_id = m.merchant_id)
            )
            WHERE (:search = '' OR m.merchant_name LIKE :search_like)
            GROUP BY m.merchant_type, m.merchant_id, m.merchant_name, m.wallet, m.fixed_percentage
            ORDER BY m.merchant_name ASC
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            "search" => $search,
            "search_like" => "%{$search}%",
        ]);
    } elseif ($report === "merchant-transactions") {
        $sql = "
            SELECT p.id AS purchase_id, c.name AS customer_name, c.phone AS customer_phone,
                   p.amount AS purchase_amount,
                   CASE WHEN UPPER(p.status) IN ('CONFIRMED', 'APPROVED') THEN
                       (SELECT COALESCE(SUM(pt.points), 0)
                        FROM points pt
                        WHERE pt.purchase_id = p.id
                           OR (p.transaction_id IS NOT NULL AND pt.reference_id = p.transaction_id))
                   ELSE 0 END AS points_debited,
                   p.status, p.created_at AS date
            FROM ({$merchantSql}) m
            JOIN purchases p ON (
                (m.merchant_type = 'shop' AND (p.shop_id = m.merchant_id OR p.shop_id = m.account_id)) OR
                (m.merchant_type = 'service' AND (p.service_id = m.merchant_id OR p.service_id = m.account_id)) OR
                (m.merchant_type = 'seller' AND (p.seller_id = m.merchant_id OR p.seller_id = m.account_id))
            )
            LEFT JOIN customers c ON c.user_id = p.customer_id
            WHERE m.merchant_type = :merchant_type
              AND m.merchant_id = :merchant_id
              AND (:detail_from_empty = '' OR DATE(p.created_at) >= :detail_from_date)
              AND (:detail_to_empty = '' OR DATE(p.created_at) <= :detail_to_date)
              AND (:search = '' OR c.name LIKE :search_name OR c.phone LIKE :search_phone)
            ORDER BY p.created_at DESC, p.id DESC
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            "merchant_type" => $merchantType,
            "merchant_id" => $merchantId,
            "detail_from_empty" => $from,
            "detail_from_date" => $from,
            "detail_to_empty" => $to,
            "detail_to_date" => $to,
            "search" => $search,
            "search_name" => "%{$search}%",
            "search_phone" => "%{$search}%",
        ]);
    } else {
        $sql = "
            SELECT m.merchant_name AS merchant, m.merchant_type AS type, m.wallet,
                   activity.amount, activity.direction, activity.activity_date AS date,
                   m.fixed_percentage AS percentage
            FROM (
                SELECT 'shop' AS merchant_type, p.shop_id AS merchant_id,
                       (SELECT COALESCE(SUM(pt.points), 0)
                        FROM points pt
                        WHERE pt.purchase_id = p.id
                           OR (p.transaction_id IS NOT NULL AND pt.reference_id = p.transaction_id)) AS amount,
                       'debit' AS direction, p.created_at AS activity_date
                FROM purchases p
                WHERE p.shop_id IS NOT NULL AND UPPER(p.status) IN ('CONFIRMED', 'APPROVED')
                UNION ALL
                SELECT 'service', p.service_id,
                       (SELECT COALESCE(SUM(pt.points), 0)
                        FROM points pt
                        WHERE pt.purchase_id = p.id
                           OR (p.transaction_id IS NOT NULL AND pt.reference_id = p.transaction_id)),
                       'debit', p.created_at
                FROM purchases p
                WHERE p.service_id IS NOT NULL AND UPPER(p.status) IN ('CONFIRMED', 'APPROVED')
                UNION ALL
                SELECT 'seller', p.seller_id,
                       (SELECT COALESCE(SUM(pt.points), 0)
                        FROM points pt
                        WHERE pt.purchase_id = p.id
                           OR (p.transaction_id IS NOT NULL AND pt.reference_id = p.transaction_id)),
                       'debit', p.created_at
                FROM purchases p
                WHERE p.seller_id IS NOT NULL AND UPPER(p.status) IN ('CONFIRMED', 'APPROVED')
                UNION ALL
                SELECT LOWER(wr.user_type), wr.user_id, wr.amount, 'credit',
                       COALESCE(wr.updated_at, wr.created_at)
                FROM wallet_requests wr
                WHERE LOWER(wr.status) = 'approved'
            ) activity
            JOIN ({$merchantSql}) m ON m.merchant_type = activity.merchant_type
                AND (m.merchant_id = activity.merchant_id OR m.account_id = activity.merchant_id)
            WHERE (:search = '' OR m.merchant_name LIKE :search_like)
              AND (:from_empty = '' OR DATE(activity.activity_date) >= :from_date)
              AND (:to_empty = '' OR DATE(activity.activity_date) <= :to_date)
            ORDER BY activity.activity_date DESC, activity.merchant_type ASC, activity.merchant_id ASC
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            "search" => $search,
            "search_like" => "%{$search}%",
            "from_empty" => $from,
            "from_date" => $from,
            "to_empty" => $to,
            "to_date" => $to,
        ]);
    }

    respond(200, ["status" => "success", "data" => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
} catch (Throwable $e) {
    error_log("Reports API error: " . $e->getMessage());
    respond(500, ["status" => "error", "message" => "Unable to load report data.", "data" => []]);
}
