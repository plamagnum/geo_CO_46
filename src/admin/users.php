<?php
/**
 * Управління користувачами (адмін)
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/database.php';

requireAdmin();

$pdo        = getDB();
ensureSchoolsSchema($pdo);
$csrfToken  = generateCsrfToken();
$message    = '';
$error      = '';
$newPassword = null;

// Обробка дій
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $error = 'Помилка безпеки. Спробуйте ще раз.';
    } else {
        $action = $_POST['action'] ?? '';
        $userId = (int)($_POST['user_id'] ?? 0);

        if ($action === 'delete' && $userId > 0) {
            // Заборона видалення себе
            if ($userId === (int)$_SESSION['user_id']) {
                $error = 'Ви не можете видалити свій акаунт!';
            } else {
                $stmt = $pdo->prepare('DELETE FROM users WHERE id = ?');
                $stmt->execute([$userId]);
                $message = 'Користувача видалено успішно.';
            }
        } elseif ($action === 'reset_password' && $userId > 0) {
            $stmt = $pdo->prepare('SELECT id, first_name, last_name, role FROM users WHERE id = ?');
            $stmt->execute([$userId]);
            $target = $stmt->fetch();
            if (!$target || $target['role'] !== 'user') {
                $error = 'Скинути пароль можна лише учню.';
            } else {
                $plain = generateStudentPassword();
                $stmt = $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
                $stmt->execute([password_hash($plain, PASSWORD_DEFAULT), $userId]);
                vaultStorePassword($pdo, $userId, $plain);
                $newPassword = [
                    'name'     => $target['last_name'] . ' ' . $target['first_name'],
                    'password' => $plain,
                ];
            }
        } elseif ($action === 'rename' && $userId > 0) {
            $fn = trim((string)($_POST['first_name'] ?? ''));
            $ln = trim((string)($_POST['last_name'] ?? ''));
            if ($fn === '' || $ln === '' || mb_strlen($fn) > 100 || mb_strlen($ln) > 100) {
                $error = "Вкажіть прізвище та ім'я (до 100 символів).";
            } else {
                $pdo->prepare('UPDATE users SET first_name = ?, last_name = ? WHERE id = ?')->execute([$fn, $ln, $userId]);
                $message = "Прізвище та ім'я змінено.";
            }
        } elseif ($action === 'change_school' && $userId > 0) {
            $schoolId = (int)($_POST['school_id'] ?? 0);
            $check = $pdo->prepare('SELECT id FROM schools WHERE id = ?');
            $check->execute([$schoolId]);
            if ($schoolId > 0 && !$check->fetch()) {
                $error = 'Школу не знайдено.';
            } else {
                $pdo->prepare('UPDATE users SET school_id = ? WHERE id = ?')->execute([$schoolId ?: null, $userId]);
                $message = 'Школу учня змінено.';
            }
        } elseif ($action === 'change_role' && $userId > 0) {
            $newRole = $_POST['role'] ?? 'user';
            if (!in_array($newRole, ['user', 'admin'])) {
                $error = 'Невірна роль.';
            } elseif ($userId === (int)$_SESSION['user_id']) {
                $error = 'Ви не можете змінити свою роль!';
            } else {
                $stmt = $pdo->prepare('UPDATE users SET role = ? WHERE id = ?');
                $stmt->execute([$newRole, $userId]);
                $message = 'Роль змінено успішно.';
            }
        }
    }
}

// Сортування та фільтри (GET)
$sortMap = [
    'name'    => 'u.last_name %s, u.first_name %s',
    'school'  => 'sc.name IS NULL, sc.name %s, c.name %s, u.last_name',
    'class'   => 'c.name IS NULL, c.name %s, sc.name %s, u.last_name',
    'created' => 'u.created_at %s',
];
$sort = $_GET['sort'] ?? '';
$dir = (($_GET['dir'] ?? 'asc') === 'desc') ? 'DESC' : 'ASC';
$filterSchool = (int)($_GET['school_id'] ?? 0);
$filterClass = (int)($_GET['class_id'] ?? 0);

$orderBy = 'u.role DESC, u.created_at DESC';
if (isset($sortMap[$sort])) {
    $orderBy = 'u.role DESC, ' . str_replace('%s', $dir, $sortMap[$sort]);
} else {
    $sort = '';
}
$where = [];
$params = [];
if ($filterSchool > 0) { $where[] = 'u.school_id = ?'; $params[] = $filterSchool; }
if ($filterClass > 0) { $where[] = 'u.class_id = ?'; $params[] = $filterClass; }

$stmt = $pdo->prepare('
    SELECT u.*, c.name as class_name
    FROM users u
    LEFT JOIN classes c ON u.class_id = c.id
    LEFT JOIN schools sc ON u.school_id = sc.id
    ' . ($where ? 'WHERE ' . implode(' AND ', $where) : '') . '
    ORDER BY ' . $orderBy);
$stmt->execute($params);
$users = $stmt->fetchAll();
$allClasses = $pdo->query('SELECT id, name FROM classes ORDER BY name')->fetchAll();

function sortLink(string $key, string $label, string $cur, string $dir): string
{
    $q = $_GET;
    $q['sort'] = $key;
    $q['dir'] = ($cur === $key && $dir === 'ASC') ? 'desc' : 'asc';
    $arrow = $cur === $key ? ($dir === 'ASC' ? ' ▲' : ' ▼') : '';
    return '<a href="?' . e(http_build_query($q)) . '" style="color:inherit;text-decoration:none">' . e($label) . $arrow . '</a>';
}

$schools = listSchools($pdo);

$pageTitle = 'Управління користувачами';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="admin-header">
    <h1 class="page-title">Управління користувачами</h1>
    <a href="/admin/index.php" class="btn btn-outline">← Назад</a>
</div>

<?php if ($message): ?>
    <div class="alert alert-success"><?= e($message) ?></div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="alert alert-error"><?= e($error) ?></div>
<?php endif; ?>
<?php if ($newPassword): ?>
    <div class="alert alert-success new-password-alert">
        🔑 Новий пароль для <strong><?= e($newPassword['name']) ?></strong>:
        <code class="new-password"><?= e($newPassword['password']) ?></code>
        <br><small>Повідомте його учню. Тут він показується лише зараз<?= vaultIsConfigured($pdo) ? ', копію збережено в <a href="/admin/passwords.php">сейфі паролів</a>' : '' ?>.</small>
    </div>
<?php endif; ?>

<p><a href="/admin/passwords.php" class="btn btn-outline btn-sm">🔒 Сейф паролів учнів</a></p>

<form method="GET" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px;align-items:center">
    <input type="hidden" name="sort" value="<?= e($sort) ?>">
    <input type="hidden" name="dir" value="<?= e(strtolower($dir)) ?>">
    <select name="school_id" class="form-select-sm" onchange="this.form.submit()">
        <option value="0">Усі школи</option>
        <?php foreach ($schools as $sc): ?>
            <option value="<?= (int)$sc['id'] ?>" <?= $filterSchool === (int)$sc['id'] ? 'selected' : '' ?>><?= e($sc['name']) ?></option>
        <?php endforeach; ?>
    </select>
    <select name="class_id" class="form-select-sm" onchange="this.form.submit()">
        <option value="0">Усі класи</option>
        <?php foreach ($allClasses as $cl): ?>
            <option value="<?= (int)$cl['id'] ?>" <?= $filterClass === (int)$cl['id'] ? 'selected' : '' ?>><?= e($cl['name']) ?></option>
        <?php endforeach; ?>
    </select>
    <?php if ($filterSchool || $filterClass || $sort): ?><a href="?" class="btn btn-outline btn-sm">Скинути</a><?php endif; ?>
</form>

<div class="table-wrapper">
    <table class="admin-table">
        <thead>
            <tr>
                <th>ID</th>
                <th><?= sortLink('name', "Ім'я", $sort, $dir) ?></th>
                <th>Email</th>
                <th><?= sortLink('school', 'Школа', $sort, $dir) ?></th>
                <th><?= sortLink('class', 'Клас', $sort, $dir) ?></th>
                <th>Роль</th>
                <th><?= sortLink('created', 'Реєстрація', $sort, $dir) ?></th>
                <th>Дії</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($users as $user): ?>
                <tr <?= $user['id'] == $_SESSION['user_id'] ? 'class="current-user"' : '' ?>>
                    <td><?= (int)$user['id'] ?></td>
                    <td>
                        <?= e($user['first_name'] . ' ' . $user['last_name']) ?>
                        <form method="POST" action="" style="display:inline" onsubmit="
                            var l = prompt('Прізвище:', this.last_name.value); if (l === null) return false;
                            var f = prompt('Ім\'я:', this.first_name.value); if (f === null) return false;
                            this.last_name.value = l; this.first_name.value = f; return true;">
                            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                            <input type="hidden" name="action" value="rename">
                            <input type="hidden" name="user_id" value="<?= (int)$user['id'] ?>">
                            <input type="hidden" name="first_name" value="<?= e($user['first_name']) ?>">
                            <input type="hidden" name="last_name" value="<?= e($user['last_name']) ?>">
                            <button type="submit" class="btn btn-outline btn-sm" title="Редагувати прізвище та ім'я">✏️</button>
                        </form>
                    </td>
                    <td><?= e($user['email']) ?></td>
                    <td>
                        <?php if ($user['role'] === 'user'): ?>
                            <form method="POST" action="" style="display:inline">
                                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                <input type="hidden" name="action" value="change_school">
                                <input type="hidden" name="user_id" value="<?= (int)$user['id'] ?>">
                                <select name="school_id" class="form-select-sm" onchange="this.form.submit()" title="Змінити школу">
                                    <option value="0">— без школи —</option>
                                    <?php foreach ($schools as $sc): ?>
                                        <option value="<?= (int)$sc['id'] ?>" <?= (int)$user['school_id'] === (int)$sc['id'] ? 'selected' : '' ?>><?= e($sc['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </form>
                        <?php else: ?>—<?php endif; ?>
                    </td>
                    <td><?= e($user['class_name'] ?? '—') ?></td>
                    <td>
                        <span class="role-badge role-<?= e($user['role']) ?>">
                            <?= $user['role'] === 'admin' ? 'Адмін' : 'Учень' ?>
                        </span>
                    </td>
                    <td><?= date('d.m.Y', strtotime($user['created_at'])) ?></td>
                    <td class="actions-cell">
                        <?php if ($user['id'] != $_SESSION['user_id']): ?>
                            <!-- Зміна ролі -->
                            <form method="POST" action="" style="display:inline">
                                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                <input type="hidden" name="action" value="change_role">
                                <input type="hidden" name="user_id" value="<?= (int)$user['id'] ?>">
                                <select name="role" class="form-select-sm" onchange="this.form.submit()" title="Змінити роль">
                                    <option value="user" <?= $user['role'] === 'user' ? 'selected' : '' ?>>Учень</option>
                                    <option value="admin" <?= $user['role'] === 'admin' ? 'selected' : '' ?>>Адмін</option>
                                </select>
                            </form>

                            <?php if ($user['role'] === 'user'): ?>
                            <!-- Скидання пароля -->
                            <form method="POST" action="" style="display:inline"
                                  onsubmit="return confirm('Згенерувати новий пароль для <?= e(addslashes($user['first_name'] . ' ' . $user['last_name'])) ?>? Старий перестане працювати.')">
                                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                <input type="hidden" name="action" value="reset_password">
                                <input type="hidden" name="user_id" value="<?= (int)$user['id'] ?>">
                                <button type="submit" class="btn btn-outline btn-sm" title="Скинути пароль">🔑 Пароль</button>
                            </form>
                            <?php endif; ?>

                            <!-- Видалення -->
                            <form method="POST" action="" style="display:inline" onsubmit="return confirm('Ви впевнені, що хочете видалити цього користувача?')">
                                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="user_id" value="<?= (int)$user['id'] ?>">
                                <button type="submit" class="btn btn-danger btn-sm">Видалити</button>
                            </form>
                        <?php else: ?>
                            <span class="text-muted">(ви)</span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
