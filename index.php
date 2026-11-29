<?php
declare(strict_types=1);
session_start();

$dbHost = getenv('DB_HOST') ?: '127.0.0.1';
$dbName = getenv('DB_NAME') ?: 'cloudshop';
$dbUser = getenv('DB_USER') ?: 'root';
$dbPass = getenv('DB_PASS') ?: '';
$dbPort = getenv('DB_PORT') ?: '3306';
$pdoOptions = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
];
$dbSslCa = getenv('DB_SSL_CA');
if ($dbSslCa) {
    $pdoOptions[PDO::MYSQL_ATTR_SSL_CA] = $dbSslCa;
    $pdoOptions[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
}
$pdo = new PDO(
    "mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset=utf8mb4",
    $dbUser,
    $dbPass,
    $pdoOptions
);

function ensureAdminAccount(PDO $pdo): void
{
    $adminEmail = 'admin@cloudshop.local';
    $adminPassword = 'anhemmot';

    $stmt = $pdo->prepare('SELECT id, password FROM users WHERE email = ? LIMIT 1');
    $stmt->execute([$adminEmail]);
    $admin = $stmt->fetch();

    if (!$admin) {
        $stmt = $pdo->prepare('INSERT INTO users (name, email, password, role, is_active) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute(['Admin', $adminEmail, password_hash($adminPassword, PASSWORD_DEFAULT), 'admin', 1]);
        return;
    }

    $updates = [
        'role' => 'admin',
        'is_active' => 1,
    ];
    if (!password_verify($adminPassword, $admin['password'])) {
        $updates['password'] = password_hash($adminPassword, PASSWORD_DEFAULT);
    }

    $fields = 'name = :name, role = :role, is_active = :is_active';
    $params = [
        ':name' => 'Admin',
        ':role' => $updates['role'],
        ':is_active' => $updates['is_active'],
    ];
    if (isset($updates['password'])) {
        $fields .= ', password = :password';
        $params[':password'] = $updates['password'];
    }
    $params[':id'] = (int) $admin['id'];
    $stmt = $pdo->prepare("UPDATE users SET {$fields} WHERE id = :id");
    $stmt->execute($params);
}

ensureAdminAccount($pdo);

$_SESSION['cart'] ??= [];
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function redirect(string $url): never
{
    header("Location: {$url}");
    exit;
}

function requireCsrf(): void
{
    $token = $_POST['csrf'] ?? null;
    if (!is_string($token) || !hash_equals($_SESSION['csrf'] ?? '', $token)) {
        http_response_code(400);
        exit('Yêu cầu không hợp lệ. Vui lòng tải lại trang.');
    }
}

function currentUser(): ?array
{
    return $_SESSION['user'] ?? null;
}

function requireLogin(): array
{
    $user = currentUser();
    if (!$user) {
        redirect('?page=login');
    }
    return $user;
}

function requireAdmin(): array
{
    $user = requireLogin();
    if ($user['role'] !== 'admin') {
        http_response_code(403);
        exit('Bạn không có quyền truy cập trang này.');
    }
    return $user;
}

function money(mixed $amount): string
{
    return number_format((float) $amount, 0, ',', '.') . ' ₫';
}

$action = $_POST['action'] ?? '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();

    switch ($action) {
        case 'register':
            $name = trim($_POST['name'] ?? '');
            $email = filter_var(trim($_POST['email'] ?? ''), FILTER_VALIDATE_EMAIL);
            $password = $_POST['password'] ?? '';
            if ($name === '' || !$email || strlen($password) < 8) {
                $_SESSION['flash'] = 'Vui lòng nhập tên, email hợp lệ và mật khẩu từ 8 ký tự.';
                redirect('?page=register');
            }
            $stmt = $pdo->prepare('INSERT INTO users (name, email, password, role) VALUES (?, ?, ?, ?)');
            try {
                $stmt->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT), 'customer']);
            } catch (PDOException $error) {
                if ($error->getCode() === '23000') {
                    $_SESSION['flash'] = 'Email này đã được đăng ký.';
                    redirect('?page=register');
                }
                throw $error;
            }
            session_regenerate_id(true);
            $_SESSION['user'] = ['id' => (int) $pdo->lastInsertId(), 'name' => $name, 'email' => $email, 'role' => 'customer'];
            redirect('?page=products');

        case 'login':
            $stmt = $pdo->prepare('SELECT id, name, email, password, role, is_active FROM users WHERE email = ? LIMIT 1');
            $stmt->execute([trim($_POST['email'] ?? '')]);
            $user = $stmt->fetch();
            if (!$user || !$user['is_active'] || !password_verify($_POST['password'] ?? '', $user['password'])) {
                $_SESSION['flash'] = 'Email hoặc mật khẩu không đúng, hoặc tài khoản đã bị khóa.';
                redirect('?page=login');
            }
            session_regenerate_id(true);
            $_SESSION['user'] = ['id' => (int) $user['id'], 'name' => $user['name'], 'email' => $user['email'], 'role' => $user['role']];
            redirect($user['role'] === 'admin' ? '?page=admin' : '?page=products');

        case 'logout':
            $_SESSION = [];
            session_regenerate_id(true);
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            $_SESSION['cart'] = [];
            redirect('?');

        case 'add_to_cart':
            $id = (int) ($_POST['product_id'] ?? 0);
            $stmt = $pdo->prepare('SELECT id, stock FROM products WHERE id = ? AND is_active = 1');
            $stmt->execute([$id]);
            $product = $stmt->fetch();
            if ($product && $product['stock'] > 0) {
                $_SESSION['cart'][$id] = min((int) ($_SESSION['cart'][$id] ?? 0) + 1, (int) $product['stock']);
                $_SESSION['flash'] = 'Đã thêm sản phẩm vào giỏ hàng.';
            } else {
                $_SESSION['flash'] = 'Sản phẩm hiện đã hết hàng.';
            }
            redirect('?page=product&id=' . $id);

        case 'update_cart':
            foreach (($_POST['quantity'] ?? []) as $id => $quantity) {
                $id = (int) $id;
                $quantity = max(0, (int) $quantity);
                $stmt = $pdo->prepare('SELECT stock FROM products WHERE id = ? AND is_active = 1');
                $stmt->execute([$id]);
                $stock = $stmt->fetchColumn();
                if (!$stock || !$quantity) {
                    unset($_SESSION['cart'][$id]);
                } else {
                    $_SESSION['cart'][$id] = min($quantity, (int) $stock);
                }
            }
            redirect('?page=cart');

        case 'checkout':
            $user = requireLogin();
            $address = trim($_POST['address'] ?? '');
            $phone = trim($_POST['phone'] ?? '');
            $paymentMethod = $_POST['payment_method'] ?? '';
            if ($address === '' || $phone === '' || !in_array($paymentMethod, ['cod', 'bank_transfer'], true) || !$_SESSION['cart']) {
                $_SESSION['flash'] = 'Vui lòng kiểm tra địa chỉ, số điện thoại, phương thức thanh toán và giỏ hàng.';
                redirect('?page=checkout');
            }
            $pdo->beginTransaction();
            try {
                $lines = [];
                $total = 0.0;
                foreach ($_SESSION['cart'] as $id => $quantity) {
                    $stmt = $pdo->prepare('SELECT id, name, price, stock FROM products WHERE id = ? AND is_active = 1 FOR UPDATE');
                    $stmt->execute([(int) $id]);
                    $product = $stmt->fetch();
                    if (!$product || $product['stock'] < $quantity) {
                        throw new RuntimeException('Một sản phẩm trong giỏ vừa hết hàng hoặc không đủ số lượng.');
                    }
                    $lines[] = [$product, (int) $quantity];
                    $total += (float) $product['price'] * (int) $quantity;
                }
                $stmt = $pdo->prepare('INSERT INTO orders (user_id, total_amount, shipping_address, phone, status) VALUES (?, ?, ?, ?, ?)');
                $stmt->execute([$user['id'], $total, $address, $phone, 'pending']);
                $orderId = (int) $pdo->lastInsertId();
                $detail = $pdo->prepare('INSERT INTO order_details (order_id, product_id, quantity, unit_price) VALUES (?, ?, ?, ?)');
                $reduceStock = $pdo->prepare('UPDATE products SET stock = stock - ? WHERE id = ?');
                foreach ($lines as [$product, $quantity]) {
                    $detail->execute([$orderId, $product['id'], $quantity, $product['price']]);
                    $reduceStock->execute([$quantity, $product['id']]);
                }
                $payment = $pdo->prepare('INSERT INTO payments (order_id, method, status) VALUES (?, ?, ?)');
                $payment->execute([$orderId, $paymentMethod, 'pending']);
                $pdo->commit();
            } catch (Throwable $error) {
                $pdo->rollBack();
                if ($error instanceof RuntimeException) {
                    $_SESSION['flash'] = $error->getMessage();
                    redirect('?page=cart');
                }
                throw $error;
            }
            $_SESSION['cart'] = [];
            $_SESSION['flash'] = "Đặt hàng thành công! Mã đơn hàng #{$orderId}.";
            redirect('?page=orders');

        case 'cancel_order':
            $user = requireLogin();
            $orderId = (int) ($_POST['order_id'] ?? 0);
            $pdo->beginTransaction();
            $stmt = $pdo->prepare('UPDATE orders SET status = ? WHERE id = ? AND user_id = ? AND status = ?');
            $stmt->execute(['cancelled', $orderId, $user['id'], 'pending']);
            if ($stmt->rowCount()) {
                $stmt = $pdo->prepare('UPDATE products p JOIN order_details d ON d.product_id = p.id SET p.stock = p.stock + d.quantity WHERE d.order_id = ?');
                $stmt->execute([$orderId]);
                $pdo->commit();
                $_SESSION['flash'] = 'Đã hủy đơn hàng.';
            } else {
                $pdo->rollBack();
                $_SESSION['flash'] = 'Đơn hàng không còn đủ điều kiện để hủy.';
            }
            redirect('?page=orders');

        case 'save_product':
            requireAdmin();
            $id = (int) ($_POST['product_id'] ?? 0);
            $data = [
                trim($_POST['name'] ?? ''),
                (int) ($_POST['category_id'] ?? 0),
                trim($_POST['description'] ?? ''),
                max(0, (float) ($_POST['price'] ?? 0)),
                max(0, (int) ($_POST['stock'] ?? 0)),
                trim($_POST['image_url'] ?? ''),
            ];
            if ($data[0] === '' || $data[1] < 1 || $data[3] <= 0) {
                $_SESSION['flash'] = 'Tên, danh mục và giá sản phẩm là bắt buộc.';
                redirect('?page=admin');
            }
            if ($id) {
                $stmt = $pdo->prepare('UPDATE products SET name=?, category_id=?, description=?, price=?, stock=?, image_url=? WHERE id=?');
                $stmt->execute([...$data, $id]);
            } else {
                $stmt = $pdo->prepare('INSERT INTO products (name, category_id, description, price, stock, image_url) VALUES (?, ?, ?, ?, ?, ?)');
                $stmt->execute($data);
            }
            redirect('?page=admin');

        case 'delete_product':
            requireAdmin();
            $stmt = $pdo->prepare('UPDATE products SET is_active = 0 WHERE id = ?');
            $stmt->execute([(int) ($_POST['product_id'] ?? 0)]);
            redirect('?page=admin');

        case 'update_order':
            requireAdmin();
            $status = $_POST['status'] ?? '';
            if (in_array($status, ['confirmed', 'processing', 'shipped', 'completed', 'cancelled'], true)) {
                $orderId = (int) ($_POST['order_id'] ?? 0);
                $pdo->beginTransaction();
                $stmt = $pdo->prepare('SELECT status FROM orders WHERE id = ? FOR UPDATE');
                $stmt->execute([$orderId]);
                $currentStatus = $stmt->fetchColumn();
                if ($currentStatus && $currentStatus !== 'cancelled' && $currentStatus !== 'completed') {
                    if ($status === 'cancelled') {
                        $stmt = $pdo->prepare('UPDATE products p JOIN order_details d ON d.product_id = p.id SET p.stock = p.stock + d.quantity WHERE d.order_id = ?');
                        $stmt->execute([$orderId]);
                    }
                    $stmt = $pdo->prepare('UPDATE orders SET status = ? WHERE id = ?');
                    $stmt->execute([$status, $orderId]);
                    $pdo->commit();
                    $_SESSION['flash'] = 'Đã cập nhật trạng thái đơn hàng.';
                } else {
                    $pdo->rollBack();
                    $_SESSION['flash'] = 'Không thể cập nhật đơn hàng đã hoàn tất hoặc đã hủy.';
                }
            }
            redirect('?page=admin');

        case 'update_customer':
            requireAdmin();
            $userId = (int) ($_POST['user_id'] ?? 0);
            $active = (int) ($_POST['is_active'] ?? 0) === 1 ? 1 : 0;
            $stmt = $pdo->prepare('UPDATE users SET is_active = ? WHERE id = ? AND role = ?');
            $stmt->execute([$active, $userId, 'customer']);
            $_SESSION['flash'] = 'Đã cập nhật trạng thái tài khoản khách hàng.';
            redirect('?page=admin');

        case 'add_category':
            requireAdmin();
            $name = trim($_POST['name'] ?? '');
            if ($name !== '') {
                $stmt = $pdo->prepare('INSERT INTO categories (name) VALUES (?)');
                try {
                    $stmt->execute([$name]);
                    $_SESSION['flash'] = 'Đã thêm danh mục.';
                } catch (PDOException $error) {
                    if ($error->getCode() !== '23000') {
                        throw $error;
                    }
                    $_SESSION['flash'] = 'Tên danh mục này đã tồn tại.';
                }
            }
            redirect('?page=admin');

        case 'update_profile':
            $user = requireLogin();
            $name = trim($_POST['name'] ?? '');
            if ($name !== '') {
                $stmt = $pdo->prepare('UPDATE users SET name = ? WHERE id = ?');
                $stmt->execute([$name, $user['id']]);
                $_SESSION['user']['name'] = $name;
                $_SESSION['flash'] = 'Đã cập nhật thông tin tài khoản.';
            }
            redirect('?page=profile');
    }
}

$page = $_GET['page'] ?? 'home';
$user = currentUser();
$cartCount = array_sum($_SESSION['cart']);
$categories = $pdo->query('SELECT id, name FROM categories WHERE is_active = 1 ORDER BY name')->fetchAll();
$flash = $_SESSION['flash'] ?? '';
unset($_SESSION['flash']);

function csrfField(): string
{
    return '<input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '">';
}

function productCard(array $product): void
{
    ?>
    <article class="product-card">
        <a class="product-image" href="?page=product&id=<?= (int) $product['id'] ?>">
            <img src="<?= e($product['image_url'] ?: 'https://images.unsplash.com/photo-1494438639946-1ebd1d20bf85?auto=format&fit=crop&w=800&q=80') ?>" alt="<?= e($product['name']) ?>" loading="lazy">
            <?php if ((int) $product['stock'] < 5): ?><span class="stock-tag">Sắp hết hàng</span><?php endif; ?>
        </a>
        <div class="product-info">
            <small><?= e($product['category_name'] ?? 'Sản phẩm') ?></small>
            <a class="product-name" href="?page=product&id=<?= (int) $product['id'] ?>"><?= e($product['name']) ?></a>
            <div class="product-bottom"><strong><?= money($product['price']) ?></strong>
                <form method="post"><?= csrfField() ?><input type="hidden" name="action" value="add_to_cart"><input type="hidden" name="product_id" value="<?= (int) $product['id'] ?>"><button class="add-btn" aria-label="Thêm vào giỏ hàng">+</button></form>
            </div>
        </div>
    </article>
    <?php
}

$productQuery = 'SELECT p.*, c.name AS category_name FROM products p JOIN categories c ON c.id=p.category_id WHERE p.is_active=1';
$featuredProducts = $pdo->query($productQuery . ' ORDER BY p.created_at DESC LIMIT 8')->fetchAll();
?>
<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="CloudShop - mua sắm trực tuyến tiện lợi, giao hàng tận nơi.">
    <title>CloudShop — Mua sắm mỗi ngày</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="style.css" rel="stylesheet">
</head>
<body>
<div class="topline">Miễn phí giao hàng cho đơn từ 500.000 ₫ <span>Hỗ trợ khách hàng: 1900 1234</span></div>
<header class="site-header">
    <div class="container header-main">
        <a class="brand" href="?"><span class="brand-mark">C</span> cloud<span>shop</span></a>
        <form class="search-form" method="get" action="">
            <input type="hidden" name="page" value="products">
            <input name="q" value="<?= e($_GET['q'] ?? '') ?>" placeholder="Tìm sản phẩm bạn yêu thích..." aria-label="Tìm kiếm sản phẩm">
            <button aria-label="Tìm kiếm">⌕</button>
        </form>
        <div class="header-actions">
            <a href="?page=orders" class="header-link"><span>◷</span><small>Đơn hàng</small></a>
            <a href="?page=cart" class="header-link"><span>♧<i><?= (int) $cartCount ?></i></span><small>Giỏ hàng</small></a>
            <?php if ($user): ?>
                <a href="?page=<?= $user['role'] === 'admin' ? 'admin' : 'profile' ?>" class="header-link"><span>♙</span><small><?= e($user['name']) ?></small></a>
            <?php else: ?>
                <a href="?page=login" class="header-link"><span>♙</span><small>Tài khoản</small></a>
            <?php endif; ?>
        </div>
    </div>
    <nav class="category-nav">
        <div class="container nav-inner">
            <a href="?page=products" class="all-categories">☰ &nbsp; Danh mục sản phẩm</a>
            <?php foreach (array_slice($categories, 0, 6) as $category): ?><a href="?page=products&category=<?= (int) $category['id'] ?>"><?= e($category['name']) ?></a><?php endforeach; ?>
            <a href="?page=products">Ưu đãi hôm nay</a>
        </div>
    </nav>
</header>

<main class="container main-content">
<?php if ($flash): ?><div class="alert alert-info alert-dismissible fade show"><?= e($flash) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>

<?php if ($page === 'home'): ?>
    <section class="hero">
        <div class="hero-copy"><span class="eyebrow">BỘ SƯU TẬP MỚI 2026</span><h1>Không gian sống<br><em>đúng chất riêng.</em></h1><p>Tuyển chọn những món đồ tinh tế, nâng tầm từng khoảnh khắc thường ngày.</p><a class="button-dark" href="?page=products">Khám phá ngay <span>→</span></a></div>
        <div class="hero-image"><img src="https://images.unsplash.com/photo-1600210492486-724fe5c67fb0?auto=format&fit=crop&w=1400&q=85" alt="Không gian phòng khách hiện đại"></div>
        <div class="hero-index">01 <span>/ 03</span></div>
    </section>
    <section class="benefits"><div><b>✳</b><span><strong>Giao hàng toàn quốc</strong><small>Nhanh chóng, an toàn</small></span></div><div><b>↺</b><span><strong>Đổi trả trong 7 ngày</strong><small>Mua sắm thật an tâm</small></span></div><div><b>♡</b><span><strong>Thanh toán bảo mật</strong><small>Nhiều hình thức linh hoạt</small></span></div><div><b>☏</b><span><strong>Luôn sẵn sàng hỗ trợ</strong><small>Đồng hành cùng bạn</small></span></div></section>
    <section class="section-block"><div class="section-heading"><div><span class="eyebrow">DÀNH RIÊNG CHO BẠN</span><h2>Sản phẩm nổi bật</h2></div><a href="?page=products" class="text-link">Xem tất cả <span>→</span></a></div><div class="product-grid"><?php foreach ($featuredProducts as $product) productCard($product); ?></div></section>
<?php elseif ($page === 'products'): ?>
    <?php
    $sql = $productQuery;
    $params = [];
    if (!empty($_GET['q'])) { $sql .= ' AND (p.name LIKE ? OR p.description LIKE ?)'; $params[] = '%' . $_GET['q'] . '%'; $params[] = '%' . $_GET['q'] . '%'; }
    if (!empty($_GET['category'])) { $sql .= ' AND p.category_id = ?'; $params[] = (int) $_GET['category']; }
    $sql .= ' ORDER BY p.created_at DESC';
    $stmt = $pdo->prepare($sql); $stmt->execute($params); $products = $stmt->fetchAll();
    ?>
    <div class="breadcrumb-line"><a href="?">Trang chủ</a> / Sản phẩm</div>
    <section class="listing-layout"><aside class="filters"><h3>Danh mục</h3><a href="?page=products">Tất cả sản phẩm</a><?php foreach ($categories as $category): ?><a href="?page=products&category=<?= (int) $category['id'] ?>"><?= e($category['name']) ?></a><?php endforeach; ?><div class="filter-note">Sản phẩm được cập nhật thường xuyên. Tìm kiếm để khám phá bộ sưu tập mới nhất.</div></aside>
    <div class="listing-main"><div class="section-heading"><div><span class="eyebrow">CỬA HÀNG CLOUDSHOP</span><h2><?= !empty($_GET['q']) ? 'Kết quả tìm kiếm' : 'Tất cả sản phẩm' ?></h2></div><span class="result-count"><?= count($products) ?> sản phẩm</span></div><?php if ($products): ?><div class="product-grid"><?php foreach ($products as $product) productCard($product); ?></div><?php else: ?><div class="empty-state">Chưa tìm thấy sản phẩm phù hợp.</div><?php endif; ?></div></section>
<?php elseif ($page === 'product'): ?>
    <?php $stmt = $pdo->prepare($productQuery . ' AND p.id=?'); $stmt->execute([(int) ($_GET['id'] ?? 0)]); $product = $stmt->fetch(); ?>
    <?php if (!$product): ?><div class="empty-state">Không tìm thấy sản phẩm này.</div><?php else: ?>
        <div class="breadcrumb-line"><a href="?">Trang chủ</a> / <a href="?page=products">Sản phẩm</a> / <?= e($product['name']) ?></div>
        <section class="detail-layout"><div class="detail-image"><img src="<?= e($product['image_url']) ?>" alt="<?= e($product['name']) ?>"></div><div class="detail-copy"><span class="eyebrow"><?= e($product['category_name']) ?></span><h1><?= e($product['name']) ?></h1><p class="detail-rating">★★★★★ <span>Được khách hàng yêu thích</span></p><div class="detail-price"><?= money($product['price']) ?></div><p class="detail-description"><?= nl2br(e($product['description'])) ?></p><p class="availability"><?= (int) $product['stock'] > 0 ? '✓ Còn ' . (int) $product['stock'] . ' sản phẩm trong kho' : 'Tạm hết hàng' ?></p><form method="post"><?= csrfField() ?><input type="hidden" name="action" value="add_to_cart"><input type="hidden" name="product_id" value="<?= (int) $product['id'] ?>"><button class="button-dark" <?= (int) $product['stock'] < 1 ? 'disabled' : '' ?>>Thêm vào giỏ hàng <span>→</span></button></form><div class="detail-promise">Miễn phí đổi trả trong 7 ngày &nbsp; · &nbsp; Giao hàng toàn quốc</div></div></section>
    <?php endif; ?>
<?php elseif ($page === 'cart'): ?>
    <?php
    $cartProducts = [];
    $subtotal = 0;
    if ($_SESSION['cart']) {
        $ids = array_map('intval', array_keys($_SESSION['cart']));
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("SELECT p.*, c.name AS category_name FROM products p JOIN categories c ON c.id=p.category_id WHERE p.id IN ({$marks}) AND p.is_active=1");
        $stmt->execute($ids); $cartProducts = $stmt->fetchAll();
        foreach ($cartProducts as $item) $subtotal += $item['price'] * $_SESSION['cart'][$item['id']];
    }
    ?>
    <div class="breadcrumb-line"><a href="?">Trang chủ</a> / Giỏ hàng</div><div class="section-heading"><div><span class="eyebrow">SẮP THUỘC VỀ BẠN</span><h2>Giỏ hàng</h2></div></div>
    <?php if (!$cartProducts): ?><div class="empty-state">Giỏ hàng của bạn đang trống. <a href="?page=products">Tiếp tục mua sắm →</a></div><?php else: ?>
    <form method="post" class="cart-layout"><?= csrfField() ?><input type="hidden" name="action" value="update_cart"><div class="cart-items"><?php foreach ($cartProducts as $item): ?><div class="cart-item"><img src="<?= e($item['image_url']) ?>" alt=""><div class="cart-item-info"><a href="?page=product&id=<?= (int) $item['id'] ?>"><?= e($item['name']) ?></a><small><?= e($item['category_name']) ?></small><strong><?= money($item['price']) ?></strong></div><input class="quantity-input" type="number" min="0" max="<?= (int) $item['stock'] ?>" name="quantity[<?= (int) $item['id'] ?>]" value="<?= (int) $_SESSION['cart'][$item['id']] ?>" aria-label="Số lượng"><button class="remove-link" type="submit" onclick="this.form.elements['quantity[<?= (int) $item['id'] ?>]'].value=0">Xóa</button></div><?php endforeach; ?><button class="button-outline" type="submit">Cập nhật giỏ hàng</button></div><aside class="order-summary"><h3>Tóm tắt đơn hàng</h3><div><span>Tạm tính</span><strong><?= money($subtotal) ?></strong></div><div><span>Phí vận chuyển</span><span>Tính ở bước tiếp theo</span></div><hr><div class="summary-total"><span>Tổng cộng</span><strong><?= money($subtotal) ?></strong></div><a class="button-dark w-100" href="?page=checkout">Tiến hành đặt hàng <span>→</span></a><a class="continue-link" href="?page=products">← Tiếp tục mua sắm</a></aside></form>
    <?php endif; ?>
<?php elseif ($page === 'checkout'): ?>
    <?php requireLogin(); ?>
    <div class="breadcrumb-line"><a href="?">Trang chủ</a> / <a href="?page=cart">Giỏ hàng</a> / Thanh toán</div><div class="section-heading"><div><span class="eyebrow">CHỈ CÒN MỘT BƯỚC</span><h2>Thông tin giao hàng</h2></div></div>
    <?php if (!$_SESSION['cart']): ?><div class="empty-state">Giỏ hàng đang trống. <a href="?page=products">Chọn sản phẩm</a></div><?php else: ?>
    <form method="post" class="checkout-layout"><?= csrfField() ?><input type="hidden" name="action" value="checkout"><div class="checkout-form"><label>Địa chỉ nhận hàng<input required name="address" placeholder="Số nhà, đường, phường/xã, quận/huyện, tỉnh/thành"></label><label>Số điện thoại<input required name="phone" type="tel" placeholder="09xx xxx xxx"></label><label>Phương thức thanh toán<select name="payment_method"><option value="cod">Thanh toán khi nhận hàng (COD)</option><option value="bank_transfer">Chuyển khoản ngân hàng</option></select></label><p class="secure-note">Thông tin thanh toán được lưu an toàn. Không nhập số thẻ ngân hàng tại đây.</p></div><aside class="order-summary"><h3>Đơn hàng của bạn</h3><?php foreach ($_SESSION['cart'] as $id => $quantity): $stmt = $pdo->prepare('SELECT name, price FROM products WHERE id=? AND is_active=1'); $stmt->execute([(int) $id]); $line = $stmt->fetch(); if ($line): ?><div><span><?= e($line['name']) ?> × <?= (int) $quantity ?></span><strong><?= money($line['price'] * $quantity) ?></strong></div><?php endif; endforeach; ?><hr><button class="button-dark w-100">Đặt hàng <span>→</span></button></aside></form>
    <?php endif; ?>
<?php elseif ($page === 'login' || $page === 'register'): ?>
    <section class="auth-wrap"><div class="auth-card"><span class="eyebrow">CHÀO MỪNG ĐẾN CLOUDSHOP</span><h2><?= $page === 'login' ? 'Đăng nhập' : 'Tạo tài khoản' ?></h2><p><?= $page === 'login' ? 'Đăng nhập để theo dõi đơn hàng và mua sắm thuận tiện hơn.' : 'Tham gia cùng chúng tôi để lưu lại những lựa chọn yêu thích.' ?></p><form method="post"><?= csrfField() ?><input type="hidden" name="action" value="<?= $page === 'login' ? 'login' : 'register' ?>"><?php if ($page === 'register'): ?><label>Họ và tên<input required name="name" autocomplete="name"></label><?php endif; ?><label>Email<input required type="email" name="email" autocomplete="email"></label><label>Mật khẩu<input required type="password" name="password" minlength="<?= $page === 'register' ? '8' : '1' ?>" autocomplete="<?= $page === 'login' ? 'current-password' : 'new-password' ?>"></label><button class="button-dark w-100"><?= $page === 'login' ? 'Đăng nhập' : 'Đăng ký' ?> <span>→</span></button></form><div class="auth-switch"><?= $page === 'login' ? 'Chưa có tài khoản?' : 'Đã có tài khoản?' ?> <a href="?page=<?= $page === 'login' ? 'register' : 'login' ?>"><?= $page === 'login' ? 'Đăng ký ngay' : 'Đăng nhập' ?></a></div></div></section>
<?php elseif ($page === 'orders'): ?>
    <?php $user = requireLogin(); $stmt = $pdo->prepare('SELECT * FROM orders WHERE user_id=? ORDER BY created_at DESC'); $stmt->execute([$user['id']]); $orders = $stmt->fetchAll(); ?>
    <div class="section-heading"><div><span class="eyebrow">TÀI KHOẢN CỦA BẠN</span><h2>Lịch sử đơn hàng</h2></div></div>
    <?php if (!$orders): ?><div class="empty-state">Bạn chưa có đơn hàng nào. <a href="?page=products">Mua sắm ngay →</a></div><?php else: ?><div class="table-responsive"><table class="table order-table"><thead><tr><th>Mã đơn</th><th>Ngày đặt</th><th>Địa chỉ</th><th>Tổng tiền</th><th>Trạng thái</th><th></th></tr></thead><tbody><?php foreach ($orders as $order): ?><tr><td>#<?= (int) $order['id'] ?></td><td><?= e(date('d/m/Y', strtotime($order['created_at']))) ?></td><td><?= e($order['shipping_address']) ?></td><td><?= money($order['total_amount']) ?></td><td><span class="status status-<?= e($order['status']) ?>"><?= e($order['status']) ?></span></td><td><?php if ($order['status'] === 'pending'): ?><form method="post" onsubmit="return confirm('Bạn có chắc muốn hủy đơn này?')"><?= csrfField() ?><input type="hidden" name="action" value="cancel_order"><input type="hidden" name="order_id" value="<?= (int) $order['id'] ?>"><button class="remove-link">Hủy đơn</button></form><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
<?php elseif ($page === 'profile'): ?>
    <?php $user = requireLogin(); ?>
    <section class="auth-wrap"><div class="auth-card"><span class="eyebrow">TÀI KHOẢN CỦA BẠN</span><h2>Thông tin cá nhân</h2><form method="post"><?= csrfField() ?><input type="hidden" name="action" value="update_profile"><label>Họ và tên<input required name="name" value="<?= e($user['name']) ?>"></label><label>Email<input disabled value="<?= e($user['email']) ?>"></label><button class="button-dark w-100">Lưu thay đổi <span>→</span></button></form><form method="post" class="logout-form"><?= csrfField() ?><input type="hidden" name="action" value="logout"><button class="button-outline w-100">Đăng xuất</button></form></div></section>
<?php elseif ($page === 'admin'): ?>
    <?php
    requireAdmin();
    $stats = [
        'products' => (int) $pdo->query('SELECT COUNT(*) FROM products WHERE is_active=1')->fetchColumn(),
        'orders' => (int) $pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn(),
        'customers' => (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role='customer'")->fetchColumn(),
        'revenue' => (float) $pdo->query("SELECT COALESCE(SUM(total_amount),0) FROM orders WHERE status='completed'")->fetchColumn(),
    ];
    $products = $pdo->query('SELECT p.*, c.name AS category_name FROM products p JOIN categories c ON c.id=p.category_id ORDER BY p.created_at DESC')->fetchAll();
    $orders = $pdo->query('SELECT o.*, u.name AS customer_name FROM orders o JOIN users u ON u.id=o.user_id ORDER BY o.created_at DESC LIMIT 20')->fetchAll();
    $customers = $pdo->query("SELECT id, name, email, is_active, created_at FROM users WHERE role='customer' ORDER BY created_at DESC LIMIT 50")->fetchAll();
    $editProduct = null;
    if (!empty($_GET['edit'])) {
        $stmt = $pdo->prepare('SELECT * FROM products WHERE id=?');
        $stmt->execute([(int) $_GET['edit']]);
        $editProduct = $stmt->fetch();
    }
    ?>
    <div class="admin-heading"><div><span class="eyebrow">CLOUDSHOP CONTROL CENTER</span><h2>Quản trị cửa hàng</h2></div><form method="post"><?= csrfField() ?><input type="hidden" name="action" value="logout"><button class="button-outline">Đăng xuất</button></form></div>
    <div class="stats-grid"><div><small>SẢN PHẨM</small><strong><?= $stats['products'] ?></strong></div><div><small>ĐƠN HÀNG</small><strong><?= $stats['orders'] ?></strong></div><div><small>KHÁCH HÀNG</small><strong><?= $stats['customers'] ?></strong></div><div><small>DOANH THU ĐÃ HOÀN TẤT</small><strong><?= money($stats['revenue']) ?></strong></div></div>
    <section class="admin-section"><h3><?= $editProduct ? 'Chỉnh sửa sản phẩm' : 'Thêm sản phẩm mới' ?></h3><form method="post" class="admin-product-form"><?= csrfField() ?><input type="hidden" name="action" value="save_product"><input type="hidden" name="product_id" value="<?= (int) ($editProduct['id'] ?? 0) ?>"><label>Tên sản phẩm<input required name="name" value="<?= e($editProduct['name'] ?? '') ?>"></label><label>Danh mục<select name="category_id" required><?php foreach ($categories as $category): ?><option value="<?= (int) $category['id'] ?>" <?= (int) ($editProduct['category_id'] ?? 0) === (int) $category['id'] ? 'selected' : '' ?>><?= e($category['name']) ?></option><?php endforeach; ?></select></label><label>Giá (₫)<input required type="number" min="1" name="price" value="<?= e($editProduct['price'] ?? '') ?>"></label><label>Tồn kho<input required type="number" min="0" name="stock" value="<?= e($editProduct['stock'] ?? 0) ?>"></label><label class="wide-field">URL ảnh (Cloudinary)<input name="image_url" type="url" value="<?= e($editProduct['image_url'] ?? '') ?>"></label><label class="wide-field">Mô tả<textarea name="description" rows="2"><?= e($editProduct['description'] ?? '') ?></textarea></label><button class="button-dark"><?= $editProduct ? 'Lưu sản phẩm' : 'Thêm sản phẩm' ?> <span>→</span></button></form></section>
    <section class="admin-section"><h3>Danh sách sản phẩm</h3><div class="table-responsive"><table class="table order-table"><thead><tr><th>Sản phẩm</th><th>Danh mục</th><th>Giá</th><th>Tồn kho</th><th>Thao tác</th></tr></thead><tbody><?php foreach ($products as $item): ?><tr><td><?= e($item['name']) ?><?= !$item['is_active'] ? ' (đã ẩn)' : '' ?></td><td><?= e($item['category_name']) ?></td><td><?= money($item['price']) ?></td><td><?= (int) $item['stock'] ?></td><td><a href="?page=admin&edit=<?= (int) $item['id'] ?>" class="text-link">Sửa</a> &nbsp;<?php if ($item['is_active']): ?><form method="post" class="inline-form" onsubmit="return confirm('Ẩn sản phẩm này?')"><?= csrfField() ?><input type="hidden" name="action" value="delete_product"><input type="hidden" name="product_id" value="<?= (int) $item['id'] ?>"><button class="remove-link">Ẩn</button></form><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div></section>
    <section class="admin-section"><h3>Đơn hàng gần đây</h3><div class="table-responsive"><table class="table order-table"><thead><tr><th>Mã đơn</th><th>Khách hàng</th><th>Ngày đặt</th><th>Tổng tiền</th><th>Trạng thái / Cập nhật</th></tr></thead><tbody><?php foreach ($orders as $order): ?><tr><td>#<?= (int) $order['id'] ?></td><td><?= e($order['customer_name']) ?></td><td><?= e(date('d/m/Y', strtotime($order['created_at']))) ?></td><td><?= money($order['total_amount']) ?></td><td><form method="post" class="status-form"><?= csrfField() ?><input type="hidden" name="action" value="update_order"><input type="hidden" name="order_id" value="<?= (int) $order['id'] ?>"><select name="status"><?php foreach (['pending','confirmed','processing','shipped','completed','cancelled'] as $status): ?><option value="<?= $status ?>" <?= $order['status'] === $status ? 'selected' : '' ?>><?= e($status) ?></option><?php endforeach; ?></select><button class="button-small">Lưu</button></form></td></tr><?php endforeach; ?></tbody></table></div></section>
    <section class="admin-section"><h3>Quản lý danh mục</h3><form method="post" class="category-form"><?= csrfField() ?><input type="hidden" name="action" value="add_category"><input required name="name" maxlength="100" placeholder="Tên danh mục mới"><button class="button-small">Thêm danh mục</button></form></section>
    <section class="admin-section"><h3>Khách hàng</h3><div class="table-responsive"><table class="table order-table"><thead><tr><th>Khách hàng</th><th>Email</th><th>Ngày tạo</th><th>Trạng thái</th><th></th></tr></thead><tbody><?php foreach ($customers as $customer): ?><tr><td><?= e($customer['name']) ?></td><td><?= e($customer['email']) ?></td><td><?= e(date('d/m/Y', strtotime($customer['created_at']))) ?></td><td><?= $customer['is_active'] ? 'Đang hoạt động' : 'Đã khóa' ?></td><td><form method="post"><?= csrfField() ?><input type="hidden" name="action" value="update_customer"><input type="hidden" name="user_id" value="<?= (int) $customer['id'] ?>"><input type="hidden" name="is_active" value="<?= $customer['is_active'] ? 0 : 1 ?>"><button class="button-small"><?= $customer['is_active'] ? 'Khóa' : 'Mở khóa' ?></button></form></td></tr><?php endforeach; ?></tbody></table></div></section>
<?php else: ?>
    <div class="empty-state">Trang không tồn tại. <a href="?">Về trang chủ</a></div>
<?php endif; ?>
</main>
<footer class="site-footer"><div class="container footer-main"><a class="brand" href="?"><span class="brand-mark">C</span> cloud<span>shop</span></a><p>Mua sắm tinh tế, sống trọn từng khoảnh khắc.</p><span>© <?= date('Y') ?> CloudShop. Thiết kế cho trải nghiệm mua sắm tốt hơn.</span></div></footer>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
