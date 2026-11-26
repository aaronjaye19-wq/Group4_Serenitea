<?php
// Product id from the URL: 0 = add a new product, otherwise edit that product.
$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$page_title = $id ? 'Edit Product' : 'Add Product';
require_once __DIR__ . '/includes/admin-header.php';

// Default (empty) values for a new product.
$product = [
    'name'         => '',
    'description'  => '',
    'category'     => '',
    'price'        => '',
    'image_url'    => '',
    'is_available' => 1,
];

// Editing: load the existing product to prefill the form (redirect if it does not exist).
if ($id) {
    $stmt = $pdo->prepare("SELECT * FROM products WHERE id = ?");
    $stmt->execute([$id]);
    $existing = $stmt->fetch();
    if ($existing) $product = $existing;
    else { redirect('admin/products.php'); }
}

$errors  = [];
$message = '';

// Form submitted: read the fields (keep the current image unless a new one is uploaded).
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name        = trim($_POST['name'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $category    = trim($_POST['category'] ?? '');
    $price       = $_POST['price'] ?? '';
    $image_url   = $product['image_url'] ?? '';
    $is_available = isset($_POST['is_available']) ? 1 : 0;

    // Image upload: accept only JPG/PNG/WEBP/GIF up to 5MB, checked by real file type,
    // saved with a random file name in assets/uploads/.
    if (!empty($_FILES['product_image']['name'])) {
        $allowed_types = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
        $file_type = mime_content_type($_FILES['product_image']['tmp_name']);
        if ($_FILES['product_image']['error'] !== UPLOAD_ERR_OK || !isset($allowed_types[$file_type]) || $_FILES['product_image']['size'] > 5 * 1024 * 1024) {
            $errors[] = 'Please upload a JPG, PNG, WEBP, or GIF image up to 5MB.';
        } else {
            $filename = 'product-' . bin2hex(random_bytes(8)) . '.' . $allowed_types[$file_type];
            $upload_dir = dirname(__DIR__) . '/assets/uploads/';
            if (!is_dir($upload_dir)) mkdir($upload_dir, 0775, true);
            if (move_uploaded_file($_FILES['product_image']['tmp_name'], $upload_dir . $filename)) {
                $image_url = app_url('assets/uploads/' . $filename);
            } else {
                $errors[] = 'The image could not be saved. Please try again.';
            }
        }
    }

    // Validate required fields.
    if (empty($name))     $errors[] = 'Product name is required.';
    if (empty($category)) $errors[] = 'Category is required.';
    if (!is_numeric($price) || $price < 0) $errors[] = 'Valid price is required.';

    // No errors: UPDATE the product when editing, otherwise INSERT a new one, then go to the list.
    if (empty($errors)) {
        if ($id) {
            $stmt = $pdo->prepare(
                "UPDATE products SET name=?, description=?, category=?, price=?, image_url=?, is_available=? WHERE id=?"
            );
            $stmt->execute([$name, $description, $category, $price, $image_url, $is_available, $id]);
        } else {
            $stmt = $pdo->prepare(
                "INSERT INTO products (name, description, category, price, image_url, is_available) VALUES (?,?,?,?,?,?)"
            );
            $stmt->execute([$name, $description, $category, $price, $image_url, $is_available]);
        }
        redirect('admin/products.php');
    }

    $product = compact('name','description','category','price','image_url','is_available');
}

// Suggested categories for the category input (the admin can still type any value).
$categories_preset = ['Milk Tea','Fruit Tea','Coffee','Smoothies','Specials'];
?>

<?php if (!empty($errors)): ?>
<div class="alert alert-error">
    <?php foreach ($errors as $e): ?><div><?= sanitize($e) ?></div><?php endforeach; ?>
</div>
<?php endif; ?>

<div class="admin-form-card product-form-card">
    <h3><?= $id ? 'Edit Product Details' : 'New Product' ?></h3>
    <form method="POST" class="admin-form product-form-layout" enctype="multipart/form-data">

        <div class="form-group">
            <label class="form-label" for="product-name">Product Name</label>
            <input id="product-name" type="text" name="name" class="form-control" value="<?= sanitize($product['name']) ?>" placeholder="e.g. Brown Sugar Milk Tea" required>
        </div>

        <div class="form-group">
            <label class="form-label" for="product-description">Description</label>
            <textarea id="product-description" name="description" class="form-control" placeholder="Flavor and ingredients"><?= sanitize($product['description']) ?></textarea>
        </div>

        <div class="product-form-row">
            <div class="form-group">
                <label class="form-label" for="product-category">Category</label>
                <input id="product-category" type="text" name="category" class="form-control" list="cat-list" value="<?= sanitize($product['category']) ?>" placeholder="Milk Tea, Fruit Tea..." required>
                <datalist id="cat-list">
                    <?php foreach ($categories_preset as $c): ?>
                        <option value="<?= sanitize($c) ?>">
                    <?php endforeach; ?>
                </datalist>
            </div>
            <div class="form-group">
                <label class="form-label" for="product-price">Base Price (PHP)</label>
                <input id="product-price" type="number" name="price" class="form-control" value="<?= sanitize($product['price']) ?>" placeholder="0.00" step="0.01" min="0" required>
            </div>
        </div>

        <div class="form-group">
            <label class="form-label" for="product-image">Product Image <span style="font-weight:400;color:#9898B5;">(optional, max 5MB)</span></label>
            <div class="image-upload-control">
                <input id="product-image" type="file" name="product_image" accept="image/jpeg,image/png,image/webp,image/gif">
            </div>
        </div>

        <div class="form-group">
            <label style="display:flex;align-items:center;gap:10px;cursor:pointer;">
                <input type="checkbox" name="is_available" value="1" <?= $product['is_available'] ? 'checked' : '' ?> style="width:16px;height:16px;accent-color:#7C4A2D;">
                <span class="form-label" style="margin:0;">Available on menu</span>
            </label>
        </div>

        <div class="product-form-actions">
            <button type="submit" class="btn btn-primary"><?= $id ? 'Save Changes' : 'Add Product' ?></button>
            <a href="<?= app_url('admin/products.php') ?>" class="btn btn-secondary">Cancel</a>
        </div>
    </form>
</div>

<?php include __DIR__ . '/includes/admin-footer.php'; ?>
