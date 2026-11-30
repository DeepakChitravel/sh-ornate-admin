<?php
// C:\xampp\htdocs\sh-ornate-admin\security.php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/config/database.php';

// Download SQL Backup
if (isset($_GET['action']) && $_GET['action'] === 'backup_db' && $adminRole === 'super_admin') {
    logAdminAction($pdo, $adminId, 'DATABASE_BACKUP_DOWNLOADED', 'Full SQL backup exported');
    header('Content-Type: application/sql');
    header('Content-Disposition: attachment; filename="sh_ornate_db_backup_' . date('Ymd_His') . '.sql"');

    $tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
    echo "-- SH ORNATE Database Backup (" . date('Y-m-d H:i:s') . ")\n\n";
    foreach ($tables as $table) {
        $create = $pdo->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM);
        echo "DROP TABLE IF EXISTS `$table`;\n" . $create[1] . ";\n\n";
        $rows = $pdo->query("SELECT * FROM `$table`")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $vals = array_map(fn($v) => $v === null ? 'NULL' : $pdo->quote((string)$v), array_values($r));
            echo "INSERT INTO `$table` VALUES (" . implode(', ', $vals) . ");\n";
        }
        echo "\n";
    }
    exit;
}

$logs = $pdo->query("
    SELECT al.*, a.name AS admin_name 
    FROM audit_logs al LEFT JOIN admins a ON al.admin_id = a.id 
    ORDER BY al.created_at DESC LIMIT 100
")->fetchAll();

require_once __DIR__ . '/includes/header.php';
?>

<div class="bg-white p-6 rounded-xl border border-amber-200 shadow-sm">
    <div class="flex justify-between items-center mb-6">
        <div>
            <h3 class="text-base font-bold text-peacockBlue">Administrator Activity Logs & Database Backup</h3>
            <p class="text-xs text-slate-500">Every price change, approval, refund, and manual booking is recorded.</p>
        </div>
        <?php if ($adminRole === 'super_admin'): ?>
            <a href="?action=backup_db" class="bg-peacockBlue hover:bg-peacockGreen text-white px-4 py-2 rounded-lg text-xs font-semibold">
                Download Full MySQL Backup (.sql)
            </a>
        <?php endif; ?>
    </div>

    <table class="w-full text-left border-collapse text-xs">
        <thead>
            <tr class="border-b border-slate-200 uppercase text-slate-500">
                <th class="py-3">Timestamp</th>
                <th class="py-3">Admin</th>
                <th class="py-3">Action</th>
                <th class="py-3">Details</th>
                <th class="py-3">IP</th>
            </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
            <?php foreach ($logs as $l): ?>
            <tr>
                <td class="py-2.5 text-slate-500"><?= $l['created_at'] ?></td>
                <td class="py-2.5 font-semibold text-peacockBlue"><?= htmlspecialchars($l['admin_name'] ?? 'System') ?></td>
                <td class="py-2.5 font-mono text-peacockGreen"><?= htmlspecialchars($l['action']) ?></td>
                <td class="py-2.5"><?= htmlspecialchars($l['details']) ?></td>
                <td class="py-2.5 text-slate-400"><?= htmlspecialchars($l['ip_address']) ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
</div></main></div></body></html>