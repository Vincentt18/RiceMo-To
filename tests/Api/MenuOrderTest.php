<?php
declare(strict_types=1);

/**
 * The customer menu's order (MenuRepository::all): dishes that can be ordered first, best sellers
 * of the last 30 days at the top, then featured dishes; and the homepage's "Best seller" badges.
 */
final class MenuOrderTest extends ApiTestCase
{
    public function testFeaturedDishesComeFirstBeforeAnySales(): void
    {
        $menu = (new MenuRepository($this->env->db))->all();
        $featured = array_column(array_filter($menu, static fn (array $item): bool => (int)$item['is_featured'] === 1), 'slug');
        self::assertSame($featured, array_slice(array_column($menu, 'slug'), 0, count($featured)));
        self::assertStringNotContainsString('data-best-seller', $this->anonymous()->get('/index.php')->body, 'No badges without sales');
    }

    public function testBestSellersOfTheLastMonthComeFirstAndGetABadge(): void
    {
        $customer = $this->signedIn('customer');
        $this->placedOrder($customer, [['bicol-express', 4]]);
        $this->placedOrder($customer, [['iced-tea', 3]]);
        $this->placedOrder($customer, [['chicken-inasal', 1]]);
        // Not counted: a cancelled order, and sales older than 30 days.
        $cancelled = $this->placedOrder($customer, [['pancit-canton', 10]]);
        $this->env->db->prepare("UPDATE orders SET status='cancelled',cancelled_at=NOW() WHERE id=?")->execute([$cancelled['id']]);
        $old = $this->placedOrder($customer, [['berry-shake', 10]]);
        $this->env->db->prepare('UPDATE orders SET created_at=NOW() - INTERVAL 31 DAY WHERE id=?')->execute([$old['id']]);

        $menu = (new MenuRepository($this->env->db))->all();
        self::assertSame(['bicol-express', 'iced-tea', 'chicken-inasal'], array_slice(array_column($menu, 'slug'), 0, 3));
        $sold = array_column($menu, 'sold_recently', 'slug');
        self::assertSame(0, (int)$sold['pancit-canton']);
        self::assertSame(0, (int)$sold['berry-shake']);

        $page = $this->anonymous()->get('/index.php')->body;
        self::assertSame(2, substr_count($page, 'data-best-seller'), 'Only dishes that sold at least 3 get the badge');
        self::assertMatchesRegularExpression('/data-name="bicol express bowl".{0,600}Best seller/s', $page);
    }

    public function testDishesThatCannotBeOrderedGoLast(): void
    {
        $customer = $this->signedIn('customer');
        $this->placedOrder($customer, [['tapsilog-supreme', 5]]);
        $this->env->db->prepare('UPDATE menu_items SET sold_out_until=NOW() + INTERVAL 1 DAY WHERE slug=?')->execute(['tapsilog-supreme']);

        $menu = (new MenuRepository($this->env->db))->all();
        $last = end($menu);
        self::assertSame('tapsilog-supreme', $last['slug']);
        self::assertSame(0, (int)$last['is_available']);
        self::assertStringNotContainsString('data-best-seller', $this->anonymous()->get('/index.php')->body, 'A sold-out dish is not shown as a best seller');
    }
}
