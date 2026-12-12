<?php
declare(strict_types=1);

/**
 * Delivery proof photos are deleted 90 days after the delivery (DeliveryProofRetention), as the
 * Privacy Notice says. The delivery record and its cash handover stay; the admin page, the photo
 * address and the rider's history say the photo was deleted.
 */
final class DeliveryProofRetentionTest extends ApiTestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) unlink($file);
        }
        parent::tearDown();
    }

    public function testPhotosOlderThan90DaysAreDeletedButTheDeliveryIsKept(): void
    {
        $rider = $this->createUser('rider');
        $old = $this->deliveredOrder('RM-OLD', $rider['id'], 91, remitted: true);
        $recent = $this->deliveredOrder('RM-RECENT', $rider['id'], 89);

        // The owner opening the dashboard runs the clean-up.
        $admin = $this->signedIn('admin');
        $this->assertStatus(200, $admin->get('/admin/dashboard.php'));

        self::assertFileDoesNotExist($old['file']);
        self::assertSame('', $this->value('SELECT image_path FROM delivery_proofs WHERE order_id=?', [$old['id']]));
        self::assertNotNull($this->value('SELECT cod_remitted_at FROM delivery_proofs WHERE order_id=?', [$old['id']]), 'Cash handover record kept');
        self::assertFileExists($recent['file']);
        self::assertSame($recent['path'], $this->value('SELECT image_path FROM delivery_proofs WHERE order_id=?', [$recent['id']]));

        // Admin views.
        $gone = $admin->get('/api/deliveries/proof.php?order_id=' . $old['id']);
        $this->assertStatus(410, $gone);
        self::assertStringContainsString('deleted after 90 days', $gone->body);
        $this->assertStatus(200, $admin->get('/api/deliveries/proof.php?order_id=' . $recent['id']));
        $page = $admin->get('/admin/delivery-proof.php?order_id=' . $old['id']);
        $this->assertStatus(200, $page);
        self::assertStringContainsString('deleted automatically 90 days after the delivery', $page->body);
        self::assertStringNotContainsString('<img', $page->body);

        // The rider's history.
        $riderBrowser = $this->anonymous();
        $riderBrowser->signIn($rider['email'], self::PASSWORD);
        $history = $riderBrowser->get('/api/deliveries/history.php?period=all');
        $this->assertStatus(200, $history);
        $photos = array_column($history->json()['deliveries'], 'has_photo', 'order_number');
        self::assertSame(['RM-RECENT' => true, 'RM-OLD' => false], $photos);
    }

    /** @return array{id:int, path:string, file:string} a completed cash delivery with a proof photo taken $daysAgo days ago */
    private function deliveredOrder(string $number, int $riderId, int $daysAgo, bool $remitted = false): array
    {
        $this->env->db->prepare(
            "INSERT INTO orders (order_number,order_type,status,payment_method,payment_status,subtotal,total,customer_name,customer_phone,delivery_address,rider_id,created_at,completed_at)
             VALUES (?,'delivery','completed','cod','paid','100.00','100.00','Juan Dela Cruz',?,'1 Test St',?,NOW() - INTERVAL ? DAY,NOW() - INTERVAL ? DAY)"
        )->execute([$number, self::PHONE, $riderId, $daysAgo, $daysAgo]);
        $orderId = (int)$this->env->db->lastInsertId();

        $name = bin2hex(random_bytes(24)) . '.jpg';
        $file = dirname(__DIR__, 2) . '/src/storage/delivery-proofs/' . $name;
        file_put_contents($file, base64_decode('/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/wAALCAABAAEBAREA/8QAFAABAAAAAAAAAAAAAAAAAAAACf/EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8AKp//2Q==', true));
        $this->files[] = $file;
        $path = 'delivery-proofs/' . $name;
        $this->env->db->prepare(
            'INSERT INTO delivery_proofs (order_id,rider_id,image_path,cod_remitted_at,created_at) VALUES (?,?,?,' . ($remitted ? 'NOW()' : 'NULL') . ',NOW() - INTERVAL ? DAY)'
        )->execute([$orderId, $riderId, $path, $daysAgo]);
        return ['id' => $orderId, 'path' => $path, 'file' => $file];
    }
}
