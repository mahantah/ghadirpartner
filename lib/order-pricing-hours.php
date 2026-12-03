<?php
declare(strict_types=1);

/** Decide the pricing date using the company clock, independently of the phone. */
final class GpOrderPricingHours
{
    /** Return the next calendar date for a deferred quote, or null during sales hours. */
    public static function deferredDate(DateTimeImmutable $instant): ?string
    {
        $hours = json_decode((string)file_get_contents(dirname(__DIR__).'/config/order-pricing-hours.yaml'), true, 16, JSON_THROW_ON_ERROR);
        if (!is_int($hours['opens']) || !is_int($hours['closes']) || $hours['opens'] < 0 ||
            $hours['closes'] > 24 || $hours['opens'] >= $hours['closes']) {
            throw new RuntimeException('Invalid ordering hours');
        }
        $local = $instant->setTimezone(new DateTimeZone($hours['timezone']));
        $hour = (int)$local->format('G');
        return $hour >= $hours['opens'] && $hour < $hours['closes'] ? null : $local->modify('+1 day')->format('Y-m-d');
    }
}
