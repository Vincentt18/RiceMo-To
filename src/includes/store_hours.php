<?php
declare(strict_types=1);

function normalize_store_time_string(string $time): ?string
{
    $time = trim($time);
    if ($time === '') {
        return null;
    }
    $dt = DateTimeImmutable::createFromFormat('H:i', $time) ?: DateTimeImmutable::createFromFormat('H:i:s', $time);
    if ($dt === false) {
        return null;
    }
    $normalized = strlen($time) === 5 ? $dt->format('H:i') : $dt->format('H:i:s');
    if ($normalized !== $time && $dt->format('H:i') !== $time) {
        // Accept equivalent values like 09:00:00
        if ($dt->format('H:i:s') !== $time) {
            return null;
        }
    }
    return $dt->format('H:i:s');
}

function store_time_for_input(?string $time): string
{
    $normalized = normalize_store_time_string((string)$time);
    if ($normalized === null) {
        return '';
    }
    return substr($normalized, 0, 5);
}

function format_store_time_display(?string $time): string
{
    $normalized = normalize_store_time_string((string)$time);
    if ($normalized === null) {
        return '';
    }
    return (new DateTimeImmutable('2000-01-01 ' . $normalized))->format('g:i A');
}

function format_business_hours_display(?string $openTime, ?string $closeTime, string $prefix = 'Daily'): string
{
    $open = format_store_time_display($openTime);
    $close = format_store_time_display($closeTime);
    if ($open === '' || $close === '') {
        return '';
    }
    $prefix = trim($prefix) !== '' ? trim($prefix) : 'Daily';
    return $prefix . ' · ' . $open . ' – ' . $close;
}

function is_within_business_hours(?string $openTime, ?string $closeTime, ?DateTimeImmutable $now = null): ?bool
{
    $open = normalize_store_time_string((string)$openTime);
    $close = normalize_store_time_string((string)$closeTime);
    if ($open === null || $close === null) {
        return null;
    }
    $now = $now ?? new DateTimeImmutable('now');
    $today = $now->format('Y-m-d');
    $openAt = new DateTimeImmutable($today . ' ' . $open);
    $closeAt = new DateTimeImmutable($today . ' ' . $close);
    if ($open === $close) {
        return true;
    }
    if ($closeAt > $openAt) {
        return $now >= $openAt && $now < $closeAt;
    }
    // Overnight hours (e.g. 18:00-02:00)
    return $now >= $openAt || $now < $closeAt;
}

/**
 * When a dish the kitchen marks sold out comes back on the menu: at the start of the next business
 * session, so "sold out" always means "for the rest of this session".
 * - During business hours: the next opening time (for 18:00–02:00 hours, marked at 01:00: 18:00 today).
 * - Outside business hours: the opening after the next one, because a dish marked before opening
 *   (or after closing) is meant for the coming session.
 * - No hours set, or open all day: the next midnight.
 */
function sold_out_clears_at(?string $openTime, ?string $closeTime, ?DateTimeImmutable $now = null): DateTimeImmutable
{
    $now = $now ?? new DateTimeImmutable('now');
    $open = normalize_store_time_string((string)$openTime);
    $withinHours = is_within_business_hours($openTime, $closeTime, $now);
    if ($open === null || $withinHours === null || $open === normalize_store_time_string((string)$closeTime)) {
        return $now->modify('tomorrow');
    }
    $nextOpen = new DateTimeImmutable($now->format('Y-m-d') . ' ' . $open);
    if ($nextOpen <= $now) {
        $nextOpen = $nextOpen->modify('+1 day');
    }
    return $withinHours ? $nextOpen : $nextOpen->modify('+1 day');
}

function store_is_effectively_open(array $settings, ?DateTimeImmutable $now = null): ?bool
{
    if (!array_key_exists('is_open', $settings)) {
        return null;
    }
    $manuallyOpen = (int)$settings['is_open'] === 1;
    $withinHours = is_within_business_hours($settings['open_time'] ?? null, $settings['close_time'] ?? null, $now);
    if ($withinHours === null) {
        return $manuallyOpen;
    }
    return $manuallyOpen && $withinHours;
}

function store_hours_label(array $settings): string
{
    $label = trim((string)($settings['business_hours'] ?? ''));
    if ($label !== '') {
        return $label;
    }
    return format_business_hours_display($settings['open_time'] ?? null, $settings['close_time'] ?? null);
}

function store_status_text(array $settings, ?DateTimeImmutable $now = null): string
{
    if (!array_key_exists('is_open', $settings)) {
        return 'Status unavailable';
    }
    $manuallyOpen = (int)$settings['is_open'] === 1;
    $withinHours = is_within_business_hours($settings['open_time'] ?? null, $settings['close_time'] ?? null, $now);
    if (!$manuallyOpen) {
        return 'Not accepting orders';
    }
    if ($withinHours === false) {
        $openDisplay = format_store_time_display($settings['open_time'] ?? null);
        return $openDisplay !== '' ? 'Closed now · Opens at ' . $openDisplay : 'Outside business hours';
    }
    if ($withinHours === true) {
        $closeDisplay = format_store_time_display($settings['close_time'] ?? null);
        return $closeDisplay !== '' ? 'Open now · Closes at ' . $closeDisplay : 'Accepting orders';
    }
    return 'Accepting orders';
}
