<?php
/** Isolated test ledger: no customer information, no orders and no fulfilment effects. */
define('PAYTR_ADMIN_TEST_AMOUNT', 100);
function paytr_admin_test_oid(string $oid): bool
{
    return preg_match('/^KETEST[A-F0-9]{24}$/D', $oid) === 1;
}
function paytr_admin_test_schema(PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS paytr_admin_tests (
        oid VARCHAR(30) PRIMARY KEY, status VARCHAR(9) NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");
}
function paytr_admin_test_create(PDO $db): string
{
    $oid = 'KETEST' . strtoupper(bin2hex(random_bytes(12)));
    $db->prepare("INSERT INTO paytr_admin_tests (oid, status) VALUES (?, 'pending')")->execute([$oid]);
    return $oid;
}
function paytr_admin_test_stop(PDO $db, string $oid): void
{
    $db->prepare("UPDATE paytr_admin_tests SET status='failed' WHERE oid=? AND status='pending'")->execute([$oid]);
}
function paytr_admin_test_result(PDO $db, string $oid, string $status, string $total): bool
{
    if (!paytr_admin_test_oid($oid) || !in_array($status, ['success', 'failed'], true)
        || ($status === 'success' && (int)$total !== PAYTR_ADMIN_TEST_AMOUNT)) return false;
    $stmt = $db->prepare("UPDATE paytr_admin_tests SET status=? WHERE oid=? AND status='pending'");
    $stmt->execute([$status, $oid]);
    return paytr_admin_test_status($db, $oid) === $status;
}
function paytr_admin_test_status(PDO $db, string $oid): ?string
{
    if (!paytr_admin_test_oid($oid)) return null;
    $stmt = $db->prepare("SELECT status FROM paytr_admin_tests WHERE oid=?");
    $stmt->execute([$oid]);
    $value = $stmt->fetchColumn();
    return $value === false ? null : (string)$value;
}
