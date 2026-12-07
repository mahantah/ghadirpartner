<?php
declare(strict_types=1);

/** Validate public banner policy without requiring a PHP YAML extension. */
final class GpNativeBannerPolicy
{
    public static function load(string $path): array
    {
        $policy = [];
        $limits = ['max_items' => 20, 'max_title_chars' => 160, 'max_description_chars' => 1000];
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            if (!preg_match('/^([a-z_]+): ([0-9]+)$/D', $line, $match)
                || !isset($limits[$match[1]]) || isset($policy[$match[1]])
                || (int) $match[2] < 1 || (int) $match[2] > $limits[$match[1]]) {
                throw new RuntimeException('Invalid native banner policy');
            }
            $policy[$match[1]] = (int) $match[2];
        }
        if (count($policy) !== count($limits)) throw new RuntimeException('Missing native banner policy');
        return $policy;
    }
}

/** Store only app-home presentation data; never change offers, account access or orders. */
final class GpNativeBanners
{
    private array $policy;
    public function __construct(array $policy) { $this->policy = $policy; }

    /** Return all records for administrators, or only enabled records for authenticated readers. */
    public function read(array $state, bool $manage = false): array
    {
        $saved = $state['settings']['native_home_banners'] ?? ['revision' => 0, 'items' => []];
        $items = array_values(array_filter($saved['items'], static function (array $item) use ($manage): bool {
            return $manage || $item['enabled'];
        }));
        return ['revision' => $saved['revision'], 'items' => $items];
    }

    /** Reject lost updates and invalid input before replacing the list inside the existing DB lock. */
    public function replace(array &$state, array $body): array
    {
        $keys = array_keys($body); sort($keys);
        if ($keys !== ['items', 'revision'] || !is_int($body['revision']) || $body['revision'] < 0
            || !is_array($body['items']) || array_values($body['items']) !== $body['items']
            || count($body['items']) > $this->policy['max_items']) {
            throw new DomainException('فهرست بنرها معتبر نیست.', 422);
        }
        $current = $state['settings']['native_home_banners']['revision'] ?? 0;
        if ($current !== $body['revision']) throw new DomainException('بنرها تغییر کرده‌اند؛ ابتدا دوباره دریافت کنید.', 409);
        $items = []; $ids = [];
        foreach ($body['items'] as $item) {
            if (!is_array($item)) throw new DomainException('بنر معتبر نیست.', 422);
            $keys = array_keys($item); sort($keys);
            if ($keys !== ['description', 'enabled', 'id', 'image_url', 'target', 'title']
                || !is_bool($item['enabled']) || !is_string($item['id'])
                || !preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $item['id']) || isset($ids[$item['id']])
                || !$this->text($item['title'], $this->policy['max_title_chars'], true)
                || !$this->text($item['description'], $this->policy['max_description_chars'], false)
                || !is_string($item['image_url']) || strlen($item['image_url']) > 512
                || ($item['image_url'] !== '' && !preg_match('~^/assets/[A-Za-z0-9_/-]+\.(?:png|jpe?g|webp)$~iD', $item['image_url']))
                || !in_array($item['target'], ['', 'home', 'catalog', 'offers', 'new', 'orders'], true)) {
                throw new DomainException('عنوان، تصویر یا مقصد بنر معتبر نیست.', 422);
            }
            $ids[$item['id']] = true;
            $items[] = $item;
        }
        $state['settings']['native_home_banners'] = ['revision' => $current + 1, 'items' => $items];
        return $this->read($state, true);
    }

    private function text($value, int $max, bool $required): bool
    {
        return is_string($value) && (!$required || trim($value) !== '')
            && preg_match('//u', $value) === 1 && preg_match_all('/./us', $value) <= $max;
    }
}
