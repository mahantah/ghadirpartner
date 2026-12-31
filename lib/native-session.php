<?php
declare(strict_types=1);

/** Only a previously authenticated customer may enter the private PHP session store. */
final class PartnerNativeSession
{
    public static function native(): bool
    {
        return strpos($_SERVER['HTTP_USER_AGENT'] ?? '', 'GhadirPartnerNative/') === 0
            && !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    }

    public static function eligible(array $user): bool
    {
        return !empty($user['active']) && !empty($user['id']) && !empty($user['customer_id'])
            && ($user['roles'] ?? []) === ['customer'] && !empty($user['password_hash']);
    }

    public static function binding(array $user): string
    {
        return hash('sha256',serialize([(int)$user['id'],(int)$user['customer_id'],$user['password_hash']]));
    }
}
