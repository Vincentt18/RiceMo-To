<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/image_upload.php';

/**
 * Admin → Menu management: categories, add-ons and menu items with their photos.
 *
 * Each method takes the submitted form fields, saves the change and an activity log row in one
 * transaction, and returns the message to show. A refused change throws InvalidArgumentException
 * or DomainException with a message safe to show; nothing is saved.
 *
 * Photos: a photo uploaded with a change that fails is deleted again, and a photo that a saved
 * change replaced or removed is deleted once no menu item uses it.
 */
final class MenuCatalogService
{
    private const MAX_PRICE_CENTS = 10000000; // ₱100,000
    private const MAX_PHOTO_BYTES = 5 * 1024 * 1024;

    public function __construct(private PDO $pdo, private int $adminId)
    {
    }

    /**
     * Everything the menu page shows: menu items by name with their category name (null when
     * uncategorized), categories in menu order, add-ons by name, and the ingredients a new dish's
     * recipe can use (by name).
     *
     * @return array{items: list<array<string, mixed>>, categories: list<array<string, mixed>>, addons: list<array<string, mixed>>, ingredients: list<array<string, mixed>>}
     */
    public function overview(): array
    {
        return [
            'items' => $this->pdo->query('SELECT m.*,c.name AS category FROM menu_items m LEFT JOIN categories c ON c.id=m.category_id ORDER BY m.name')->fetchAll(),
            'categories' => $this->pdo->query('SELECT id,name FROM categories ORDER BY sort_order')->fetchAll(),
            'addons' => $this->pdo->query('SELECT id,name,price,is_available,sold_out_until FROM addons ORDER BY name')->fetchAll(),
            'ingredients' => $this->pdo->query('SELECT id,name,unit,cost_per_unit FROM ingredients ORDER BY name')->fetchAll(),
        ];
    }

    /** @param array<string, mixed> $form category_order: every category id, in the new order */
    public function reorderCategories(array $form): string
    {
        $order = $form['category_order'] ?? null;
        if (!is_array($order) || $order === []) {
            throw new InvalidArgumentException('Send the full category order.');
        }
        $ids = [];
        foreach ($order as $value) {
            $id = filter_var($value, FILTER_VALIDATE_INT);
            if (!$id || $id < 1 || isset($ids[$id])) {
                throw new InvalidArgumentException('The category order contains an invalid entry.');
            }
            $ids[$id] = true;
        }
        Transaction::run($this->pdo, function () use ($ids): void {
            $existing = array_map('intval', $this->pdo->query('SELECT id FROM categories FOR UPDATE')->fetchAll(PDO::FETCH_COLUMN));
            $sent = array_keys($ids);
            sort($existing);
            sort($sent);
            if ($existing !== $sent) {
                throw new DomainException('Categories changed in another window. Reload the page and try again.');
            }
            $update = $this->pdo->prepare('UPDATE categories SET sort_order=? WHERE id=?');
            $position = 1;
            foreach (array_keys($ids) as $id) {
                $update->execute([$position++, $id]);
            }
            $this->log('categories_reordered', 'category', null);
        });
        return 'Category order saved.';
    }

    /** @param array<string, mixed> $form */
    public function addCategory(array $form): string
    {
        $name = trim((string)($form['category_name'] ?? ''));
        if ($name === '' || strlen($name) > 80) {
            throw new InvalidArgumentException('Enter a category name up to 80 characters.');
        }
        Transaction::run($this->pdo, function () use ($name): void {
            $check = $this->pdo->prepare('SELECT id FROM categories WHERE name=?');
            $check->execute([$name]);
            if ($check->fetch()) {
                throw new DomainException('A category with that name already exists.');
            }
            $slug = $this->uniqueSlug('categories', self::slugify($name, 'category'), 90);
            $sortOrder = (int)$this->pdo->query('SELECT COALESCE(MAX(sort_order),0)+1 FROM categories')->fetchColumn();
            $this->pdo->prepare('INSERT INTO categories (name,slug,sort_order) VALUES (?,?,?)')->execute([$name, $slug, $sortOrder]);
            $this->log('category_created', 'category', (int)$this->pdo->lastInsertId());
        });
        return 'Category added.';
    }

    /**
     * Menu items in the category stay on the menu, uncategorized.
     * @param array<string, mixed> $form
     */
    public function deleteCategory(array $form): string
    {
        $id = filter_var($form['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$id || $id < 1) {
            throw new InvalidArgumentException('Choose a valid category to delete.');
        }
        $this->deleteRow('categories', $id, 'Category not found.', 'category_deleted', 'category');
        return 'Category deleted. Menu items in it are now uncategorized.';
    }

    /** @param array<string, mixed> $form */
    public function addAddon(array $form): string
    {
        $name = trim((string)($form['addon_name'] ?? ''));
        $priceCents = Money::toCents((string)($form['addon_price'] ?? ''));
        if ($name === '' || strlen($name) > 100 || $priceCents < 0) {
            throw new InvalidArgumentException('Enter a valid add-on name and price.');
        }
        if ($priceCents > self::MAX_PRICE_CENTS) {
            throw new InvalidArgumentException('Add-on prices can be at most ₱100,000.');
        }
        Transaction::run($this->pdo, function () use ($name, $priceCents): void {
            $this->pdo->prepare('INSERT INTO addons (name,price) VALUES (?,?)')->execute([$name, Money::fromCents($priceCents)]);
            $this->log('addon_created', 'addon', (int)$this->pdo->lastInsertId());
        });
        return 'Add-on added.';
    }

    /** @param array<string, mixed> $form */
    public function deleteAddon(array $form): string
    {
        $id = filter_var($form['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$id) {
            throw new InvalidArgumentException('Choose a valid add-on to delete.');
        }
        $this->deleteRow('addons', $id, 'Add-on not found.', 'addon_deleted', 'addon');
        return 'Add-on deleted.';
    }

    /** @param array<string, mixed> $form */
    public function deleteMenuItem(array $form): string
    {
        $id = filter_var($form['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$id) {
            throw new InvalidArgumentException('Choose a valid menu item to delete.');
        }
        $photo = Transaction::run($this->pdo, function () use ($id): ?string {
            $stmt = $this->pdo->prepare('SELECT id,image_url FROM menu_items WHERE id=? FOR UPDATE');
            $stmt->execute([$id]);
            $item = $stmt->fetch();
            if (!$item) {
                throw new DomainException('Menu item not found.');
            }
            $this->pdo->prepare('DELETE FROM menu_items WHERE id=?')->execute([$id]);
            $this->log('menu_deleted', 'menu_item', $id);
            return $item['image_url'];
        });
        $this->deletePhotoIfUnused($photo);
        return 'Menu item deleted.';
    }

    /**
     * Adds a menu item, or updates one when "id" is set. The photo is either an upload
     * ($photoUpload, one $_FILES entry) or an https:// link in "image_url"; an upload wins.
     *
     * @param array<string, mixed> $form
     * @param array<string, mixed>|null $photoUpload
     */
    public function saveMenuItem(array $form, ?array $photoUpload): string
    {
        $id = filter_var($form['id'] ?? null, FILTER_VALIDATE_INT);
        $name = trim((string)($form['name'] ?? ''));
        $description = trim((string)($form['description'] ?? ''));
        $categoryId = filter_var($form['category_id'] ?? null, FILTER_VALIDATE_INT);
        $priceCents = Money::toCents((string)($form['price'] ?? ''));
        $image = trim((string)($form['image_url'] ?? ''));
        $available = isset($form['is_available']) ? 1 : 0;
        if ($name === '' || strlen($name) > 120 || $priceCents <= 0 || strlen($description) > 3000) {
            throw new InvalidArgumentException('Enter a name, description under 3,000 characters, and positive price.');
        }
        if ($priceCents > self::MAX_PRICE_CENTS) {
            throw new InvalidArgumentException('Menu prices can be at most ₱100,000.');
        }
        // A new dish can come with its recipe (and from an AI suggestion, RecipeSuggester).
        $recipe = !$id && isset($form['recipe']) ? IngredientCatalogService::recipeAmounts($form['recipe']) : [];
        $suggestionId = !$id ? filter_var($form['ai_suggestion_id'] ?? null, FILTER_VALIDATE_INT) : false;

        $uploaded = null;
        try {
            $replaced = Transaction::run($this->pdo, function () use ($id, $name, $description, $categoryId, $priceCents, $image, $available, $photoUpload, $recipe, $suggestionId, &$uploaded): ?string {
                $previousImage = null;
                if ($id) {
                    $stmt = $this->pdo->prepare('SELECT image_url FROM menu_items WHERE id=? FOR UPDATE');
                    $stmt->execute([$id]);
                    $previous = $stmt->fetch();
                    if (!$previous) {
                        throw new DomainException('Menu item not found.');
                    }
                    $previousImage = $previous['image_url'];
                }
                if ($photoUpload !== null && (int)($photoUpload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    try {
                        $uploaded = MENU_IMAGE_URL_PREFIX . store_uploaded_image($photoUpload, menu_image_directory(), self::MAX_PHOTO_BYTES, 'Menu photo');
                    } catch (ImageUploadException $e) {
                        throw new InvalidArgumentException($e->getMessage(), 0, $e);
                    }
                    $image = $uploaded;
                } elseif ($image !== '' && !is_uploaded_menu_image($image) && (!filter_var($image, FILTER_VALIDATE_URL) || parse_url($image, PHP_URL_SCHEME) !== 'https')) {
                    throw new InvalidArgumentException('Upload a photo or paste an image link that starts with https://.');
                }
                if (strlen($image) > 500) {
                    throw new InvalidArgumentException('That image link is too long (500 characters at most). Upload the photo instead.');
                }

                $values = [$categoryId ?: null, $name, $description ?: null, $image ?: null, Money::fromCents($priceCents), $available];
                if ($id) {
                    $this->pdo->prepare('UPDATE menu_items SET category_id=?,name=?,description=?,image_url=?,price=?,is_available=? WHERE id=?')->execute([...$values, $id]);
                    $this->log('menu_updated', 'menu_item', $id);
                } else {
                    $slug = $this->uniqueSlug('menu_items', self::slugify($name, 'menu'), 140);
                    $this->pdo->prepare('INSERT INTO menu_items (category_id,name,slug,description,image_url,price,is_available) VALUES (?,?,?,?,?,?,?)')
                        ->execute([$values[0], $name, $slug, ...array_slice($values, 2)]);
                    $newId = (int)$this->pdo->lastInsertId();
                    IngredientCatalogService::insertRecipe($this->pdo, 'recipes', 'menu_item_id', $newId, $recipe);
                    $this->log('menu_created', 'menu_item', $newId);
                    if ($suggestionId) {
                        $this->recordSuggestionOutcome($suggestionId, $newId, $categoryId ?: null, $priceCents, $description, $recipe);
                    }
                }
                return $previousImage !== null && $previousImage !== ($image ?: null) ? $previousImage : null;
            });
        } catch (Throwable $e) {
            // Nothing was saved: drop the photo uploaded with this change.
            delete_uploaded_menu_image($uploaded);
            throw $e;
        }
        $this->deletePhotoIfUnused($replaced);
        return 'Menu item saved.';
    }

    /**
     * Marks the admin's AI suggestion as used for this dish: "accepted" when saved exactly as
     * suggested, "edited" otherwise. Only the admin's own unused suggestion counts.
     *
     * @param array<int, float> $recipe
     */
    private function recordSuggestionOutcome(int $suggestionId, int $menuItemId, ?int $categoryId, int $priceCents, string $description, array $recipe): void
    {
        $stmt = $this->pdo->prepare("SELECT output_json FROM ai_suggestions WHERE id=? AND requested_by=? AND status='ok' AND menu_item_id IS NULL AND feature=? FOR UPDATE");
        $stmt->execute([$suggestionId, $this->adminId, RecipeSuggester::FEATURE]);
        $output = $stmt->fetchColumn();
        $suggestion = is_string($output) ? json_decode($output, true) : null;
        if (!is_array($suggestion)) {
            return;
        }
        $outcome = RecipeSuggester::outcome($suggestion, $categoryId, $priceCents, $description, $recipe);
        $this->pdo->prepare('UPDATE ai_suggestions SET outcome=?,menu_item_id=? WHERE id=?')->execute([$outcome, $menuItemId, $suggestionId]);
    }

    /** "Chicken & Pork Bowls" → "chicken-pork-bowls"; "Bañera" → "banera". Random when nothing is left. */
    public static function slugify(string $text, string $fallbackPrefix): string
    {
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
        // Some systems spell accents out ("ñ" -> "~n", "é" -> "'e"); drop the marks.
        $ascii = is_string($ascii) ? (string)preg_replace('/[\'"`^~]/', '', $ascii) : $text;
        $slug = trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($ascii)), '-');
        return $slug !== '' ? $slug : $fallbackPrefix . '-' . bin2hex(random_bytes(4));
    }

    /** Adds -2, -3 ... until no other row in $table uses the slug. */
    private function uniqueSlug(string $table, string $base, int $maxLength): string
    {
        $base = substr($base, 0, $maxLength);
        $slug = $base;
        $check = $this->pdo->prepare("SELECT id FROM $table WHERE slug=?");
        for ($suffix = 2; ; $suffix++) {
            $check->execute([$slug]);
            if (!$check->fetch()) {
                return $slug;
            }
            $suffixText = '-' . $suffix;
            $slug = substr($base, 0, $maxLength - strlen($suffixText)) . $suffixText;
        }
    }

    private function deleteRow(string $table, int $id, string $notFound, string $action, string $entityType): void
    {
        Transaction::run($this->pdo, function () use ($table, $id, $notFound, $action, $entityType): void {
            $check = $this->pdo->prepare("SELECT id FROM $table WHERE id=? FOR UPDATE");
            $check->execute([$id]);
            if (!$check->fetch()) {
                throw new DomainException($notFound);
            }
            $this->pdo->prepare("DELETE FROM $table WHERE id=?")->execute([$id]);
            $this->log($action, $entityType, $id);
        });
    }

    /** Deletes an uploaded photo once no menu item uses it (links and seed images are left alone). */
    private function deletePhotoIfUnused(?string $url): void
    {
        if ($url === null) {
            return;
        }
        $stillUsed = $this->pdo->prepare('SELECT COUNT(*) FROM menu_items WHERE image_url=?');
        $stillUsed->execute([$url]);
        if ((int)$stillUsed->fetchColumn() === 0) {
            delete_uploaded_menu_image($url);
        }
    }

    private function log(string $action, string $entityType, ?int $entityId): void
    {
        $this->pdo->prepare('INSERT INTO activity_logs (user_id,action,entity_type,entity_id) VALUES (?,?,?,?)')
            ->execute([$this->adminId, $action, $entityType, $entityId]);
    }
}
