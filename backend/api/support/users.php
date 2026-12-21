<?php
require_once '../../config/database.php';
require_once '../../utils/response.php';
require_once '../../middleware/auth.php';
handlePreflight();
if ($_SERVER['REQUEST_METHOD'] !== 'GET') sendResponse(false, 'Method not allowed', [], [], 405);
requirePermission('support.view');
$conn = (new Database())->getConnection();
$result = $conn->query("
    SELECT u.id, u.employee_name, u.username, r.role_name
    FROM users u
    LEFT JOIN roles r ON r.id = u.role_id
    WHERE LOWER(COALESCE(u.status, 'active')) = 'active'
      AND LOWER(COALESCE(r.status, 'active')) = 'active'
      AND LOWER(REPLACE(REPLACE(REPLACE(TRIM(COALESCE(NULLIF(r.role_name, ''), u.role, '')), ' ', ''), '_', ''), '-', ''))
          NOT IN ('superadmin', 'admin', 'dealer', 'technician')
      AND NOT EXISTS (SELECT 1 FROM dealers d WHERE d.user_id = u.id)
      AND NOT EXISTS (SELECT 1 FROM technicians t WHERE t.user_id = u.id)
    ORDER BY COALESCE(NULLIF(TRIM(u.employee_name), ''), u.username) ASC, u.id ASC
");
$users = [];
while ($result && ($row = $result->fetch_assoc())) {
    $employeeName = trim((string) ($row['employee_name'] ?: $row['username']));
    if ($employeeName !== '') {
        $users[] = [
            'employee_name' => $employeeName,
            'username' => $row['username'],
            'role_name' => $row['role_name'] ?? '',
            'user_id' => (int) $row['id']
        ];
    }
}
$conn->close();
sendResponse(true, 'Support employees fetched successfully.', ['users' => $users]);
?>
