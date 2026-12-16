<?php
declare(strict_types=1);

/** Read and validate the shared business schedule independently of persisted settings. */
final class GpOrderIntakePolicyRepository
{
    private string $path;
    /** Bind the configuration source. */
    public function __construct(string $path) { $this->path = $path; }
    /** Return a validated policy and reject malformed releases before any state writes. */
    public function load(): array
    {
        $policy = json_decode((string) file_get_contents($this->path), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($policy) || count($policy) !== 4
            || !is_string($policy['time_zone'] ?? null)
            || !in_array($policy['time_zone'], DateTimeZone::listIdentifiers(), true)
            || !is_int($policy['opening_hour'] ?? null) || !is_int($policy['closing_hour'] ?? null)
            || $policy['opening_hour'] < 0 || $policy['closing_hour'] > 24
            || $policy['opening_hour'] >= $policy['closing_hour']
            || !is_bool($policy['default_enabled'] ?? null)) {
            throw new InvalidArgumentException('Invalid order intake policy');
        }
        return $policy;
    }
}

/** Facade for manual closure and the independent daily price-validity window. */
final class GpOrderIntake
{
    private array $policy;
    /** Use the repository-validated policy. */
    public function __construct(array $policy) { $this->policy = $policy; }
    /** Project only public order-intake information using the server's business time zone. */
    public function status(array $state, ?DateTimeImmutable $instant = null): array
    {
        $now = ($instant ?? new DateTimeImmutable())->setTimezone(new DateTimeZone($this->policy['time_zone']));
        $hour = (int) $now->format('G');
        $enabled = $state['settings']['order_intake_enabled'] ?? $this->policy['default_enabled'];
        if (!is_bool($enabled)) throw new DomainException('وضعیت سفارش‌گیری معتبر نیست.', 409);
        $withinHours = $hour >= $this->policy['opening_hour'] && $hour < $this->policy['closing_hour'];
        $boundary = $now->setTime($withinHours ? $this->policy['closing_hour'] : $this->policy['opening_hour'], 0);
        if ($boundary <= $now) $boundary = $boundary->modify('+1 day');
        return ['enabled' => $enabled, 'prices_current' => $withinHours, 'open_now' => $enabled && $withinHours,
            'seconds_to_boundary' => $boundary->getTimestamp() - $now->getTimestamp(),
            'opening_hour' => $this->policy['opening_hour'], 'closing_hour' => $this->policy['closing_hour'],
            'time_zone' => $this->policy['time_zone'], 'server_time' => $now->format(DateTimeInterface::ATOM)];
    }
    /** Enforce business hours and manual closure within the same transaction that would create the order. */
    public function assertOpen(array $state, ?DateTimeImmutable $instant = null): void
    {
        $status = $this->status($state, $instant);
        if (!$status['prices_current']) throw new DomainException('سفارش‌گیری بسته است. ثبت سفارش هر روز از ساعت ۹ تا ۱۸ به وقت تهران امکان‌پذیر است.', 409);
        if (!$status['enabled']) throw new DomainException('سفارش‌گیری موقتاً بسته است. لطفاً بعداً مراجعه کنید.', 409);
    }
    /** Change only intake settings while the caller owns the database write lock. */
    public function setEnabled(array &$state, bool $enabled, string $actor, string $at): array
    {
        $state['settings']['order_intake_enabled'] = $enabled;
        $state['settings']['order_intake_changed_by'] = $actor;
        $state['settings']['order_intake_changed_at'] = $at;
        return $this->status($state);
    }
}
