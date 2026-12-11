<?php
declare(strict_types=1);

/**
 * Admin → Menu management (/admin/menu.php): categories, add-ons, menu items and their photos.
 */
final class AdminMenuTest extends ApiTestCase
{
    private const PAGE = '/admin/menu.php';
    /** A 1×1 PNG. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    /** @var list<string> Menu photos that existed before the test; anything new is removed afterwards. */
    private array $photosBefore = [];
    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->photosBefore = $this->photoFiles();
    }

    protected function tearDown(): void
    {
        // Even when a test fails half-way, leave the uploads folder as it was.
        foreach (array_diff($this->photoFiles(), $this->photosBefore) as $file) {
            unlink($file);
        }
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    public function testMenuPhotosAreStoredReplacedAndRemoved(): void
    {
        $admin = $this->signedIn('admin');
        $png = $this->tempFile('photo.png', (string)base64_decode(self::PNG));
        $form = ['action' => 'save', 'name' => 'Photo Bowl', 'price' => '99', 'description' => '', 'image_url' => '', 'is_available' => 'on'];

        $this->assertSaved('Menu item saved.', $admin->postMultipart(self::PAGE, $form, ['image_file' => $png]));
        $item = $this->menuItem('Photo Bowl');
        $first = (string)$item['image_url'];
        self::assertMatchesRegularExpression('#^/uploads/menu/[a-f0-9]{48}\.png$#', $first);
        self::assertFileExists($this->photoFile($first));

        // A failed save keeps the old photo and leaves no new file behind.
        $before = $this->photoFiles();
        $this->assertRejected('positive price', $admin->postMultipart(self::PAGE, ['id' => $item['id'], 'price' => '0'] + $form, ['image_file' => $png]));
        self::assertSame($before, $this->photoFiles());
        // Refused by the database after the photo was stored (the category was deleted meanwhile).
        $this->assertRejected('Unable to save that change', $admin->postMultipart(self::PAGE, ['id' => $item['id'], 'category_id' => '999999'] + $form, ['image_file' => $png]));
        self::assertSame($before, $this->photoFiles());
        self::assertSame($first, $this->menuItem('Photo Bowl')['image_url']);

        // A file that is not an image is refused.
        $fake = $this->tempFile('fake.png', 'not really a picture');
        $this->assertRejected('Upload a JPG, PNG, or WebP image', $admin->postMultipart(self::PAGE, ['id' => $item['id']] + $form, ['image_file' => $fake]));
        self::assertSame($before, $this->photoFiles());

        // Replacing the photo deletes the old file.
        $this->assertSaved('Menu item saved.', $admin->postMultipart(self::PAGE, ['id' => $item['id']] + $form, ['image_file' => $png]));
        $second = (string)$this->menuItem('Photo Bowl')['image_url'];
        self::assertNotSame($first, $second);
        self::assertFileDoesNotExist($this->photoFile($first));
        self::assertFileExists($this->photoFile($second));

        // Deleting the item deletes its photo.
        $this->assertSaved('Menu item deleted.', $admin->postForm(self::PAGE, ['action' => 'delete_menu_item', 'id' => $item['id']]));
        self::assertFileDoesNotExist($this->photoFile($second));
    }

    private function tempFile(string $name, string $contents): string
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rm-' . bin2hex(random_bytes(4)) . '-' . $name;
        file_put_contents($path, $contents);
        $this->tempFiles[] = $path;
        return $path;
    }

    private function photoFile(string $url): string
    {
        return dirname(__DIR__, 2) . '/public/uploads/menu/' . basename($url);
    }

    /** @return list<string> */
    private function photoFiles(): array
    {
        $files = glob(dirname(__DIR__, 2) . '/public/uploads/menu/*') ?: [];
        sort($files);
        return $files;
    }

    public function testAddsCategoriesWithUniqueSlugs(): void
    {
        $admin = $this->signedIn('admin');
        $last = (int)$this->value('SELECT MAX(sort_order) FROM categories');

        $this->assertSaved('Category added.', $admin->postForm(self::PAGE, ['action' => 'add_category', 'category_name' => '  Bañera & Sides ']));
        $category = $this->category('Bañera & Sides');
        self::assertSame('banera-sides', $category['slug']);
        self::assertSame($last + 1, (int)$category['sort_order']);

        // A different name with the same slug gets a number.
        $this->assertSaved('Category added.', $admin->postForm(self::PAGE, ['action' => 'add_category', 'category_name' => 'Banera Sides']));
        self::assertSame('banera-sides-2', $this->category('Banera Sides')['slug']);
        // Nothing usable in the name: a random slug.
        $this->assertSaved('Category added.', $admin->postForm(self::PAGE, ['action' => 'add_category', 'category_name' => '!!!']));
        self::assertMatchesRegularExpression('/^category-[a-f0-9]{8}$/', $this->category('!!!')['slug']);

        $this->assertRejected('already exists', $admin->postForm(self::PAGE, ['action' => 'add_category', 'category_name' => 'Banera Sides']));
        $this->assertRejected('up to 80 characters', $admin->postForm(self::PAGE, ['action' => 'add_category', 'category_name' => str_repeat('x', 81)]));
        $this->assertRejected('up to 80 characters', $admin->postForm(self::PAGE, ['action' => 'add_category', 'category_name' => ' ']));
        self::assertSame(3, $this->rowCount('activity_logs', "action='category_created'"));
    }

    public function testReordersCategories(): void
    {
        $admin = $this->signedIn('admin');
        $ids = $this->categoryIdsInOrder();
        $reversed = array_reverse($ids);

        $this->assertSaved('Category order saved.', $admin->postForm(self::PAGE, ['action' => 'reorder_categories', 'category_order' => $reversed]));
        self::assertSame($reversed, $this->categoryIdsInOrder());
        self::assertSame(range(1, count($ids)), array_map('intval', $this->env->db->query('SELECT sort_order FROM categories ORDER BY sort_order')->fetchAll(PDO::FETCH_COLUMN)));

        $this->assertRejected('changed in another window', $admin->postForm(self::PAGE, ['action' => 'reorder_categories', 'category_order' => array_slice($ids, 1)]));
        $this->assertRejected('invalid entry', $admin->postForm(self::PAGE, ['action' => 'reorder_categories', 'category_order' => [$ids[0], $ids[0]]]));
        $this->assertRejected('full category order', $admin->postForm(self::PAGE, ['action' => 'reorder_categories']));
        self::assertSame($reversed, $this->categoryIdsInOrder(), 'Refused changes keep the saved order');
    }

    public function testDeletingCategoryKeepsItsItems(): void
    {
        $admin = $this->signedIn('admin');
        $itemId = (int)$this->value('SELECT id FROM menu_items WHERE category_id IS NOT NULL LIMIT 1');
        $categoryId = (int)$this->value('SELECT category_id FROM menu_items WHERE id=?', [$itemId]);

        $this->assertSaved('Category deleted. Menu items in it are now uncategorized.', $admin->postForm(self::PAGE, ['action' => 'delete_category', 'id' => $categoryId]));
        self::assertSame(0, $this->rowCount('categories', 'id=?', [$categoryId]));
        self::assertNull($this->value('SELECT category_id FROM menu_items WHERE id=?', [$itemId]));
        $this->assertRejected('Category not found', $admin->postForm(self::PAGE, ['action' => 'delete_category', 'id' => $categoryId]));
        $this->assertRejected('valid category', $admin->postForm(self::PAGE, ['action' => 'delete_category', 'id' => 'x']));
    }

    public function testAddsAndDeletesAddons(): void
    {
        $admin = $this->signedIn('admin');
        $this->assertSaved('Add-on added.', $admin->postForm(self::PAGE, ['action' => 'addon', 'addon_name' => 'Atchara', 'addon_price' => '15.5']));
        $id = $this->addonId('Atchara');
        self::assertSame('15.50', $this->value('SELECT price FROM addons WHERE id=?', [$id]));

        $this->assertRejected('valid add-on name and price', $admin->postForm(self::PAGE, ['action' => 'addon', 'addon_name' => '', 'addon_price' => '5']));
        $this->assertRejected('valid add-on name and price', $admin->postForm(self::PAGE, ['action' => 'addon', 'addon_name' => 'Free', 'addon_price' => '-1']));
        $this->assertRejected('at most ₱100,000', $admin->postForm(self::PAGE, ['action' => 'addon', 'addon_name' => 'Gold', 'addon_price' => '100000.01']));
        // The database refuses a second add-on with the same name.
        $this->assertRejected('Check for duplicate names', $admin->postForm(self::PAGE, ['action' => 'addon', 'addon_name' => 'Atchara', 'addon_price' => '10']));

        $this->assertSaved('Add-on deleted.', $admin->postForm(self::PAGE, ['action' => 'delete_addon', 'id' => $id]));
        self::assertSame(0, $this->rowCount('addons', 'id=?', [$id]));
        $this->assertRejected('Add-on not found', $admin->postForm(self::PAGE, ['action' => 'delete_addon', 'id' => $id]));
    }

    public function testCreatesUpdatesAndDeletesMenuItems(): void
    {
        $admin = $this->signedIn('admin');
        $categoryId = $this->categoryIdsInOrder()[0];
        $form = [
            'action' => 'save',
            'name' => 'Sisig Rice',
            'description' => 'Crispy pork sisig on garlic rice.',
            'category_id' => $categoryId,
            'price' => '129.5',
            'image_url' => 'https://images.example.test/sisig.jpg',
            'is_available' => 'on',
        ];
        $this->assertSaved('Menu item saved.', $admin->postForm(self::PAGE, $form));
        $item = $this->menuItem('Sisig Rice');
        self::assertSame('sisig-rice', $item['slug']);
        self::assertSame('129.50', $item['price']);
        self::assertSame($categoryId, (int)$item['category_id']);
        self::assertSame('https://images.example.test/sisig.jpg', $item['image_url']);
        self::assertSame('1', (string)$item['is_available']);

        // A second item with the same name gets its own slug.
        $this->assertSaved('Menu item saved.', $admin->postForm(self::PAGE, ['image_url' => ''] + $form));
        self::assertSame(['sisig-rice', 'sisig-rice-2'], $this->env->db->query("SELECT slug FROM menu_items WHERE name='Sisig Rice' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));

        // Update: unavailable, no category, no photo, no description.
        $update = ['id' => $item['id'], 'category_id' => '', 'description' => '', 'image_url' => '', 'price' => '135'] + $form;
        unset($update['is_available']);
        $this->assertSaved('Menu item saved.', $admin->postForm(self::PAGE, $update));
        $item = $this->menuItem('Sisig Rice');
        self::assertSame('sisig-rice', $item['slug'], 'Updating keeps the slug');
        self::assertSame('135.00', $item['price']);
        self::assertNull($item['category_id']);
        self::assertNull($item['description']);
        self::assertNull($item['image_url']);
        self::assertSame('0', (string)$item['is_available']);

        $this->assertSaved('Menu item deleted.', $admin->postForm(self::PAGE, ['action' => 'delete_menu_item', 'id' => $item['id']]));
        self::assertSame(0, $this->rowCount('menu_items', 'id=?', [$item['id']]));
        $this->assertRejected('Menu item not found', $admin->postForm(self::PAGE, ['action' => 'delete_menu_item', 'id' => $item['id']]));
        $this->assertRejected('Menu item not found', $admin->postForm(self::PAGE, ['id' => $item['id']] + $form));
        self::assertSame(['menu_created', 'menu_created', 'menu_updated', 'menu_deleted'], $this->env->db->query("SELECT action FROM activity_logs WHERE entity_type='menu_item' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testRejectsInvalidMenuItems(): void
    {
        $admin = $this->signedIn('admin');
        $items = $this->rowCount('menu_items');
        $valid = ['action' => 'save', 'name' => 'Tapa Rice', 'price' => '99', 'description' => '', 'image_url' => ''];
        $cases = [
            'no name' => [['name' => ''], 'Enter a name'],
            'zero price' => [['price' => '0'], 'positive price'],
            'long description' => [['description' => str_repeat('a', 3001)], 'under 3,000 characters'],
            'huge price' => [['price' => '100000.01'], 'at most ₱100,000'],
            'http image' => [['image_url' => 'http://images.example.test/a.jpg'], 'starts with https://'],
            'not a link' => [['image_url' => 'javascript:alert(1)'], 'starts with https://'],
            'long link' => [['image_url' => 'https://images.example.test/' . str_repeat('a', 480)], 'too long'],
        ];
        foreach ($cases as $case => [$changes, $message]) {
            $this->assertRejected($message, $admin->postForm(self::PAGE, array_merge($valid, $changes)));
            self::assertSame($items, $this->rowCount('menu_items'), "No item saved for: {$case}");
        }
        $this->assertRejected('valid menu action', $admin->postForm(self::PAGE, ['action' => 'rename_everything']));
    }

    public function testListsItemsCategoriesAndAddons(): void
    {
        $admin = $this->signedIn('admin');
        $this->env->db->exec("INSERT INTO menu_items (category_id,name,slug,description,price) VALUES (NULL,'Aaa Loose Item','aaa-loose-item','',10)");
        $this->env->db->exec("UPDATE addons SET is_available=0 WHERE name='Fried Egg'");
        $categories = $this->env->db->query('SELECT name FROM categories ORDER BY sort_order')->fetchAll(PDO::FETCH_COLUMN);
        $items = $this->env->db->query('SELECT name FROM menu_items ORDER BY name')->fetchAll(PDO::FETCH_COLUMN);
        $addons = $this->env->db->query('SELECT name FROM addons ORDER BY name')->fetchAll(PDO::FETCH_COLUMN);

        $page = $admin->get(self::PAGE);
        $this->assertStatus(200, $page);
        $text = static fn (array $matches): array => array_map(static fn (string $v): string => html_entity_decode($v, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $matches);

        preg_match_all('/<div><h3>(.*?)<\/h3><p>(.*?)<\/p><\/div>/', $page->body, $cards);
        self::assertSame($items, $text($cards[1]), 'Items by name');
        self::assertSame('Uncategorized', $text($cards[2])[0], 'An item without a category');
        self::assertSame($this->value('SELECT c.name FROM categories c JOIN menu_items m ON m.category_id=c.id WHERE m.slug=?', ['tapsilog-supreme']), $text($cards[2])[array_search('Tapsilog Supreme', $items, true)]);

        preg_match_all('/<span class="admin-category-name">(.*?)<\/span>/', $page->body, $names);
        self::assertSame($categories, $text($names[1]), 'Categories in their menu order');

        preg_match_all('/<li><span><b>(.*?)<\/b><small>(.*?)<\/small>/', $page->body, $addonRows);
        self::assertSame($addons, $text($addonRows[1]), 'Add-ons by name');
        self::assertSame('₱20.00 · Unavailable', $text($addonRows[2])[array_search('Fried Egg', $addons, true)]);
    }

    /** @return array<string, mixed> */
    private function category(string $name): array
    {
        $stmt = $this->env->db->prepare('SELECT * FROM categories WHERE name=?');
        $stmt->execute([$name]);
        $row = $stmt->fetch();
        self::assertIsArray($row, "Category {$name} is missing");
        return $row;
    }

    /** @return list<int> */
    private function categoryIdsInOrder(): array
    {
        return array_map('intval', $this->env->db->query('SELECT id FROM categories ORDER BY sort_order, id')->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return array<string, mixed> */
    private function menuItem(string $name): array
    {
        $stmt = $this->env->db->prepare('SELECT * FROM menu_items WHERE name=? ORDER BY id LIMIT 1');
        $stmt->execute([$name]);
        $row = $stmt->fetch();
        self::assertIsArray($row, "Menu item {$name} is missing");
        return $row;
    }
}
