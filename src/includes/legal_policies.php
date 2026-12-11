<?php
declare(strict_types=1);

const PRIVACY_NOTICE_VERSION = '2026-11-27';
const TERMS_VERSION = '2026-11-27';

function record_policy_acceptance(PDO $pdo, int $userId, string $context, ?int $orderId = null): void
{
    if ($userId < 1
        || !in_array($context, ['registration', 'checkout'], true)
        || ($context === 'registration' && $orderId !== null)
        || ($context === 'checkout' && ($orderId === null || $orderId < 1))) {
        throw new InvalidArgumentException('Invalid policy acceptance record.');
    }

    $entityType = $context === 'registration' ? 'user' : 'order';
    $entityId = $context === 'registration' ? $userId : $orderId;
    $details = json_encode([
        'acceptance_context' => $context,
        'privacy_notice_version' => PRIVACY_NOTICE_VERSION,
        'terms_version' => TERMS_VERSION,
    ], JSON_THROW_ON_ERROR);
    $stmt = $pdo->prepare(
        "INSERT INTO activity_logs (user_id,action,entity_type,entity_id,details_json)
         VALUES (?,'policy_accepted',?,?,?)"
    );
    $stmt->execute([$userId, $entityType, $entityId, $details]);
}
